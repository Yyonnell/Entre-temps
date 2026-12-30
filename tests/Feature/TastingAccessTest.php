<?php

namespace Tests\Feature;

use App\Advice\GuestTasteProfile;
use App\Mail\GuestWelcomeMail;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\BottleAxisValue;
use App\Models\Category;
use App\Models\Guest;
use App\Models\GuestTasting;
use App\Models\TastingEvent;
use App\Models\TastingEventDevice;
use App\Models\TastingEventDeviceRating;
use App\Models\TastingEventParticipant;
use App\Models\TastingEventRating;
use App\Models\TastingEventSession;
use App\Models\User;
use App\Services\CardAccess;
use App\Services\GuestIdentity;
use App\Support\RecentAuth;
use App\Tasting\GroupTaste;
use App\Tasting\Participation;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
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

    private const ACCOUNT = '/api/card/moi/degustations-organisees';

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
        $this->assertSame(2, TastingEventDevice::query()->count());
        $this->assertSame(0, TastingEventParticipant::query()->count());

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
        $first = TastingEventDevice::query()->orderBy('id')->value('id');

        $this->desk()->putJson(self::DESK."/{$id}/appareils/{$first}", ['open' => false])->assertOk()->assertJsonPath('event.people.0.open', false);
        $this->device($a)->getJson(self::EVENT."/{$id}")->assertForbidden()->assertJsonPath('message', 'Ton hôte a fermé ton accès à cette dégustation.');
        $this->device($a)->putJson(self::EVENT."/{$id}/verres/1", ['rating' => 5])->assertForbidden();
        $this->device($a)->getJson(self::EVENT)->assertOk()->assertJsonCount(0, 'events');
        $this->scan($token, $a)->assertForbidden();
        // Son accès coupé ne permet plus de s'inscrire non plus.
        $this->device($a)->getJson('/api/card/moi')->assertUnauthorized();
        $this->device($b)->getJson(self::EVENT."/{$id}")->assertOk();
        $this->desk()->putJson(self::DESK."/{$id}/appareils/{$first}", ['open' => true])->assertOk();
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
        $this->desk()->putJson(self::DESK."/{$other}/appareils/{$first}", ['open' => false])->assertNotFound();
        $this->desk()->putJson(self::DESK."/{$id}/participants/{$first}", ['open' => false])->assertNotFound();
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
            $event->devices()->create();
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

    public function test_saving_on_request_copies_the_device_glasses_privately_and_leaves_them_intact(): void
    {
        [$id, $token] = $this->event();
        $a = ['event_cookie' => $this->cookie($this->scan($token))];
        $this->device($a)->putJson(self::EVENT."/{$id}/verres/1", ['rating' => 5, 'comment' => 'Superbe'])->assertOk();
        $this->device($a)->putJson(self::EVENT."/{$id}/prenom", ['name' => 'Camille'])->assertOk();

        $r = $this->device($a)->postJson('/api/card/moi/inscription', ['first_name' => 'Zoé', 'email' => 'zoe@exemple.test', 'password' => 'souvenirs-de-cave', 'password_confirmation' => 'souvenirs-de-cave'])->assertCreated();
        // Inscrit depuis une dégustation : l'e-mail ne transmet aucun accès à la carte.
        Mail::assertSent(GuestWelcomeMail::class, fn (GuestWelcomeMail $m) => ! str_contains($m->url, 'acces='));
        $guest = Guest::query()->sole();
        $me = $a + ['guest.cookie' => $this->cookie($r, 'guest.cookie')];
        $save = self::ACCOUNT."/{$id}/appareil/carnet";
        // Verre encore masqué : rien n'est copié ni dévoilé.
        $this->assertStringNotContainsString('Glen d’Or', $this->device($me, $guest)->postJson($save)->assertOk()->getContent());
        $this->assertSame(0, GuestTasting::query()->count());
        // L'hôte sert le second verre avant de terminer.
        $this->desk()->putJson(self::DESK."/{$id}/etape", ['item' => TastingEvent::query()->where('uuid', $id)->sole()->items()->where('position', 2)->value('id')])->assertOk();
        $this->move($id, 'terminee');
        $before = $this->anonymousState();

        foreach ([1, 2] as $_) {
            $this->device($me, $guest)->postJson($save)->assertOk()->assertJsonPath('event.account', false)
                ->assertJsonPath('event.glasses.0.in_notebook', true)->assertJsonPath('event.glasses.1.in_notebook', true);
        }
        // Le verre servi sans avis entre lui aussi, « À évaluer » (décision 0067).
        $this->assertSame([5, null], GuestTasting::query()->orderByDesc('rating')->pluck('rating')->all());
        $this->assertSame([true, true], GuestTasting::query()->get()->pluck('is_private')->all());
        $tasting = GuestTasting::query()->whereNotNull('rating')->sole();
        $this->assertTrue($tasting->is_private);
        $this->assertSame([$guest->id, 5, 'Superbe'], [$tasting->guest_id, $tasting->rating, $tasting->comment]);
        $this->assertSame($before, $this->anonymousState());
        $this->assertSame(0, TastingEventParticipant::query()->count() + TastingEventRating::query()->count());
        // Le contenu du carnet demande toujours l'accès à la carte.
        $this->device($me, $guest)->getJson('/api/card/moi/carnet')->assertUnauthorized();
        $this->assertHiddenFromHosts($guest);
        $desk = $this->desk()->getJson(self::DESK."/{$id}")->assertJsonCount(1, 'event.people')->assertJsonPath('event.people.0.name', 'Camille');
        $this->assertStringNotContainsString('Zoé', $desk->getContent());
        // Carnet quitté : l'appareil ne dit plus ce qu'un carnet contient.
        $this->device($a)->getJson(self::EVENT."/{$id}")->assertOk()->assertJsonPath('event.glasses.0.in_notebook', false);
    }

    public function test_reading_signing_in_and_scanning_never_link_anonymous_participations(): void
    {
        [$first, $firstToken] = $this->event();
        [$second, $secondToken] = $this->event();
        // Tablette partagée : deux dégustations suivies sans compte, dont une coupée par l'hôte.
        $tablet = ['event_cookie' => $this->cookie($this->scan($firstToken))];
        $this->scan($secondToken, $tablet)->assertCreated();
        foreach ([[$first, 5, 'Premier'], [$second, 1, 'Second']] as [$event, $rating, $comment]) {
            $this->device($tablet)->putJson(self::EVENT."/{$event}/verres/1", ['rating' => $rating, 'comment' => $comment])->assertOk();
        }
        $cut = TastingEventDevice::query()->orderByDesc('id')->value('id');
        $this->desk()->putJson(self::DESK."/{$second}/appareils/{$cut}", ['open' => false])->assertOk();
        $before = $this->anonymousState();

        $ana = $this->account('ana@exemple.test', ['enabled' => true, 'shared' => true]);
        $ana->credential()->create(['password' => Hash::make('souvenirs-de-cave')]);
        $login = $this->device($tablet)->postJson('/api/card/moi/connexion-mot-de-passe', ['email' => 'ana@exemple.test', 'password' => 'souvenirs-de-cave'])->assertOk();
        $me = $tablet + ['guest.cookie' => $this->cookie($login, 'guest.cookie')];
        $this->device($me, $ana)->getJson(self::ACCOUNT)->assertOk()->assertJsonCount(0, 'events');
        $this->device($me)->getJson(self::EVENT)->assertOk()->assertJsonCount(1, 'events')->assertJsonPath('events.0.account', false);
        $this->device($me)->getJson(self::EVENT."/{$first}")->assertOk();
        // Scan avec son compte : sa propre participation s'ajoute, celle sans compte reste telle quelle.
        $this->scan($firstToken, $me)->assertCreated()->assertJsonPath('event.account', true)->assertJsonPath('event.glasses.0.rating', null);
        $this->device($me, $ana)->postJson(self::ACCOUNT.'/rejoindre', ['token' => $firstToken])->assertCreated();
        $this->assertSame($before, $this->anonymousState());
        $this->assertSame(0, TastingEventRating::query()->count() + GuestTasting::query()->count());

        // Seule la dégustation demandée est copiée ; celle dont l'accès est coupé est refusée.
        foreach ([$first, $second] as $event) {
            $this->move($event, 'terminee');
        }
        $before = $this->anonymousState();
        $this->device($me, $ana)->postJson(self::ACCOUNT."/{$second}/appareil/carnet")->assertForbidden();
        $this->device($me, $ana)->postJson(self::ACCOUNT."/{$first}/appareil/carnet")->assertOk();
        // Venue aussi avec son compte : ses verres sont déjà notés « À évaluer », la copie demandée complète le premier.
        $this->assertSame(['Premier', null], GuestTasting::query()->orderByDesc('comment')->pluck('comment')->all());
        // Autre personne sur la même tablette : son propre carnet, rien de changé pour la première ni pour l'hôte.
        $ben = $this->account('ben@exemple.test');
        $other = $tablet + ['guest.cookie' => app(GuestIdentity::class)->openSession($ben)[0]];
        $this->device($other)->getJson(self::EVENT."/{$first}")->assertOk()->assertJsonPath('event.glasses.0.in_notebook', false);
        $this->device($other, $ben)->getJson(self::ACCOUNT)->assertJsonCount(0, 'events');
        $this->assertSame($before, $this->anonymousState());
        // Autre appareil : le compte n'y retrouve aucune participation sans compte.
        $phone = ['guest.cookie' => $me['guest.cookie'], 'card_cookie' => $this->openCardSession($this->newLink()[1])];
        $this->device($phone, $ana)->postJson(self::ACCOUNT."/{$first}/appareil/carnet")->assertNotFound();
        $this->device($tablet)->postJson(self::ACCOUNT."/{$first}/appareil/carnet")->assertUnauthorized();
    }

    public function test_saving_beside_an_existing_participation_stays_private_and_keeps_its_ratings(): void
    {
        $guest = $this->account('ana@exemple.test', ['enabled' => true, 'shared' => true]);
        [$id, $token] = $this->event('aveugle', [$guest->uuid]);
        $session = app(GuestIdentity::class)->openSession($guest)[0];
        [, $card] = $this->newLink();
        $phone = ['card_cookie' => $this->openCardSession($card), 'guest.cookie' => $session];

        // Invitée par l'hôte : visible dans son carnet, sans QR ; l'ouvrir vaut participation.
        $this->device($phone, $guest)->getJson(self::ACCOUNT)->assertOk()->assertJsonPath('events.0.invited', true);
        $this->desk()->getJson(self::DESK."/{$id}")->assertJsonPath('event.participants', 0)->assertJsonPath('event.people.0.joined', false);
        $this->device($phone, $guest)->putJson(self::ACCOUNT."/{$id}/verres/1", ['rating' => 4])->assertOk();
        $this->device($phone, $guest)->getJson(self::ACCOUNT."/{$id}")->assertOk()->assertJsonPath('event.participants', 1);

        $tablet = ['event_cookie' => $this->cookie($this->scan($token))];
        $this->device($tablet)->putJson(self::EVENT."/{$id}/verres/1", ['rating' => 1, 'comment' => 'Avis de tablette'])->assertOk();
        $this->device($tablet)->putJson(self::EVENT."/{$id}/verres/2", ['rating' => 3, 'comment' => 'Secret de tablette'])->assertOk();
        $this->move($id, 'terminee');
        $before = $this->anonymousState();
        $here = $tablet + ['guest.cookie' => $session];
        $this->device($here, $guest)->postJson(self::ACCOUNT."/{$id}/appareil/carnet")->assertOk();

        // Le verre déjà apprécié avec le compte garde cet avis ; l'autre, encore à évaluer, reçoit celui de la tablette.
        $this->assertSame([['Glen d’Or 18 ans', 4, true], ['Kumo Harmony', 3, true]], GuestTasting::query()->orderBy('bottle_name')->get()->map(fn ($t) => [$t->bottle_name, $t->rating, $t->is_private])->all());
        $this->assertSame([4], TastingEventRating::query()->whereNotNull('rating')->pluck('rating')->all());
        $this->assertHiddenFromHosts($guest);

        // Ses propres verres restent partageables comme avant, sans doublon ni changement du souvenir privé.
        $this->device($phone, $guest)->postJson(self::ACCOUNT."/{$id}/carnet")->assertOk();
        $this->device($phone, $guest)->postJson(self::ACCOUNT."/{$id}/verres/2/carnet")->assertOk();
        $this->device($here, $guest)->postJson(self::ACCOUNT."/{$id}/appareil/carnet")->assertOk();
        $glen = GuestTasting::query()->where('bottle_name', 'Glen d’Or 18 ans')->sole();
        $this->device($phone, $guest)->putJson("/api/card/moi/carnet/degustations/{$glen->uuid}", ['tasted_on' => $glen->tasted_on->format('Y-m-d'), 'rating' => 4, 'private' => false])->assertOk();
        $this->assertSame([['Glen d’Or 18 ans', 4, false], ['Kumo Harmony', 3, true]], GuestTasting::query()->orderBy('bottle_name')->get()->map(fn ($t) => [$t->bottle_name, $t->rating, $t->is_private])->all());
        $this->assertSame($before, $this->anonymousState());
        $reviews = $this->desk()->getJson('/gestion/api/avis')->assertOk()->assertJsonCount(1, 'tastings');
        $this->assertStringNotContainsString('tablette', $reviews->getContent());

        // Coupée par l'hôte, elle ne revient ni par son compte ni en scannant de nouveau connectée.
        $this->desk()->putJson(self::DESK."/{$id}/participants/".TastingEventParticipant::query()->value('id'), ['open' => false])->assertOk();
        $this->device($phone, $guest)->getJson(self::ACCOUNT."/{$id}")->assertForbidden();
        $this->device($phone, $guest)->postJson(self::ACCOUNT.'/rejoindre', ['token' => $token])->assertForbidden();
        $this->scan($token, ['guest.cookie' => $session])->assertForbidden();
    }

    /** Tout ce qu'une participation sans compte contient, pour vérifier qu'elle reste intacte. */
    private function anonymousState(): string
    {
        return json_encode([
            TastingEventDevice::query()->orderBy('id')->get()->toArray(), TastingEventDeviceRating::query()->orderBy('id')->get()->toArray(),
            TastingEventSession::query()->whereNotNull('device_id')->orderBy('id')->get(['device_id', 'expires_at'])->toArray(),
        ]);
    }

    private function assertHiddenFromHosts(Guest $guest): void
    {
        $this->desk()->getJson('/gestion/api/avis')->assertOk()->assertJsonCount(0, 'tastings');
        $axes = GuestTasteProfile::build($guest->refresh(), [], forHosts: true)['axes'];
        $this->assertTrue(collect($axes)->every(fn (array $a) => $a['effective'] === null), 'aucun goût tiré d’un souvenir privé');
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

    /** Décision 0083 : chaque bouteille est jugée avec le goût du groupe pour son type. */
    public function test_the_group_taste_follows_the_type_of_each_bottle(): void
    {
        $peat = Axis::query()->where('key', 'fume')->value('id');
        [$ana, $ben] = [$this->account('ana@exemple.test', ['enabled' => true, 'shared' => true]), $this->account('ben@exemple.test', ['enabled' => true, 'shared' => true])];
        $made = [];
        foreach (['whisky' => 5, 'rhum' => 0] as $slug => $value) {
            for ($i = 0; $i < 3; $i++) {
                $b = Bottle::query()->create(['uuid' => (string) Str::uuid7(), 'name' => "Fictif {$slug} {$i}", 'category_id' => Category::query()->where('slug', $slug)->value('id'), 'status' => 'available', 'published_at' => now()]);
                BottleAxisValue::query()->insert(['bottle_id' => $b->id, 'axis_id' => $peat, 'value' => $value, 'certainty' => 'sourced']);
                $ana->tastings()->create(['uuid' => (string) Str::uuid7(), 'bottle_id' => $b->id, 'bottle_name' => $b->name, 'client_key' => (string) Str::uuid7(), 'tasted_on' => '2026-12-01', 'rating' => 5]);
                $made[$slug] = $b;
            }
        }
        $id = $this->desk()->postJson(self::DESK, ['title' => 'Soirée', 'mode' => 'classique', 'guests' => [$ana->uuid]])->assertCreated()->json('event.id');
        $group = fn () => GroupTaste::of(TastingEvent::query()->where('uuid', $id)->sole());
        $this->assertSame([1.0, 0.0, 1.0], [$group()->fit(['fume' => 5], 'whisky'), $group()->fit(['fume' => 5], 'rhum'), $group()->fit(['fume' => 0], 'rhum')]);
        $this->assertNull($group()->limit(['whisky', 'rhum']));
        // Type trop peu goûté : profil général, dit comme indicatif, sans nommer personne.
        $this->assertSame($group()->fit(['fume' => 5]), $group()->fit(['fume' => 5], 'gin'));
        $this->assertStringContainsString('indication', (string) $group()->limit(['gin']));
        $this->assertStringNotContainsString('ana', (string) $group()->limit(['gin']));
        // Un avis privé n'est pas utilisé, même pour un type.
        $ana->tastings()->where('bottle_id', $made['rhum']->id)->update(['is_private' => true]);
        $this->assertStringContainsString('indication', (string) $group()->limit(['rhum']));
        // Un invité sans profil partagé n'y change rien.
        $ben->profile()->update(['shared' => false]);
        $this->desk()->postJson(self::DESK."/{$id}/participants", ['guests' => [$ben->uuid]])->assertCreated();
        $this->assertSame(1.0, $group()->fit(['fume' => 5], 'whisky'));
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
