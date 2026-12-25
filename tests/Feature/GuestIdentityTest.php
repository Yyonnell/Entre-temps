<?php

namespace Tests\Feature;

use App\Backup\ExportFormat;
use App\Mail\GuestLoginLinkMail;
use App\Models\Guest;
use App\Models\GuestLoginLink;
use App\Models\GuestPasskey;
use App\Models\GuestSession;
use App\Services\CardAccess;
use App\Services\GuestIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot 3b (décision 0020) : identité invitée de Mon carnet, distincte de l'accès à la carte. */
class GuestIdentityTest extends TestCase
{
    use RefreshDatabase;

    private string $card;

    protected function setUp(): void
    {
        parent::setUp();
        config(['entretemps.guest.notebook' => true]);
        Mail::fake();
        [, $token] = $this->newLink();
        $this->card = $this->openCardSession($token);
    }

    /** Nouvel appareil : aucun cookie (ni carte ni carnet). */
    private function bare(?string $guestCookie = null): static
    {
        $this->unencryptedCookies = [];
        if ($guestCookie !== null) {
            $this->withCredentials()->withUnencryptedCookie(config('entretemps.guest.cookie'), $guestCookie);
        }

        return $this;
    }

    private function asCard(?string $guestCookie = null): static
    {
        $this->unencryptedCookies = [];
        $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $this->card);
        if ($guestCookie !== null) {
            $this->withUnencryptedCookie(config('entretemps.guest.cookie'), $guestCookie);
            $this->announce($guestCookie);
        }

        return $this;
    }

    /** L'interface annonce le carnet qu'elle affiche (repère de l'invité du cookie). */
    private function announce(string $guestCookie): void
    {
        $guest = GuestSession::query()->where('session_hash', CardAccess::hash($guestCookie))->first()?->guest;
        $guest === null ? $this->withoutHeader('X-Carnet-Ref') : $this->withHeader('X-Carnet-Ref', $guest->interfaceRef());
    }

    /** Demande un lien et retourne le jeton lu dans l'e-mail envoyé. */
    private function requestToken(string $email): string
    {
        $this->asCard()->postJson('/api/card/moi/lien', ['email' => $email])->assertOk()->assertJson(['ok' => true]);

        $url = null;
        Mail::assertSent(GuestLoginLinkMail::class, function (GuestLoginLinkMail $mail) use ($email, &$url) {
            if (! $mail->hasTo(GuestIdentity::normalizeEmail($email))) {
                return false;
            }
            $url = $mail->url;

            return true;
        });
        $this->assertMatchesRegularExpression('~/#carnet=[A-Za-z0-9_-]{43}$~', (string) $url);

        return Str::after((string) $url, '#carnet=');
    }

    private function consume(string $token): string
    {
        $response = $this->bare()->postJson('/api/card/moi/connexion', ['token' => $token])->assertOk()->assertJsonPath('identified', true);
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === config('entretemps.guest.cookie'));
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());

        return (string) $cookie->getValue();
    }

    public function test_routes_do_not_exist_while_the_notebook_is_disabled(): void
    {
        config(['entretemps.guest.notebook' => false]);

        $this->asCard()->getJson('/api/card/moi')->assertNotFound();
        $this->postJson('/api/card/moi/connexion', ['token' => str_repeat('a', 43)])->assertNotFound();
        $this->get('/')->assertOk()->assertDontSee('data-carnet', false);

        config(['entretemps.guest.notebook' => true]);
        $this->get('/')->assertSee('data-carnet="1"', false);
    }

    public function test_requesting_a_link_requires_card_access_and_stores_only_a_hash(): void
    {
        $this->postJson('/api/card/moi/lien', ['email' => 'invite@exemple.ch'])->assertUnauthorized();
        Mail::assertNothingSent();

        $token = $this->requestToken('Invite@Exemple.ch ');

        $link = GuestLoginLink::query()->sole();
        $this->assertSame('invite@exemple.ch', $link->email);
        $this->assertSame(hash('sha256', $token), $link->token_hash);
        // Aucun invité tant que l'adresse n'est pas confirmée par l'ouverture du lien.
        $this->assertSame(0, Guest::query()->count());
    }

    public function test_the_link_opens_an_identity_once_without_opening_the_card(): void
    {
        $token = $this->requestToken('invite@exemple.ch');

        // Nouvel appareil : aucune session de carte.
        $guestCookie = $this->consume($token);
        $guest = Guest::query()->sole();
        $this->assertSame('invite@exemple.ch', $guest->email);

        // Usage unique.
        $this->postJson('/api/card/moi/connexion', ['token' => $token])->assertUnauthorized();

        // L'identité n'ouvre pas la carte.
        $this->bare($guestCookie)->getJson('/api/card/bottles')->assertUnauthorized();
        $this->bare($guestCookie)->getJson('/api/card/moi')->assertUnauthorized();

        // Avec la carte : identité reconnue, adresse masquée.
        $this->asCard($guestCookie)->getJson('/api/card/moi')
            ->assertOk()->assertJson(['identified' => true, 'email' => 'i•••@exemple.ch', 'devices' => []])
            ->assertJsonMissingPath('id');
    }

    public function test_link_throttle_has_its_own_counter(): void
    {
        // Les ouvertures de carte (même adresse IP) n'épuisent pas la limite propre au carnet.
        foreach (range(1, 12) as $i) {
            [, $token] = $this->newLink("Lien {$i}");
            $this->openCardSession($token);
        }
        $this->consume($this->requestToken('invite@exemple.ch'));

        // 10 ouvertures par minute au plus (la connexion réussie ci-dessus compte pour une).
        foreach (range(1, 9) as $i) {
            $this->bare()->postJson('/api/card/moi/connexion', ['token' => str_repeat('a', 43)])->assertUnauthorized();
        }
        $this->bare()->postJson('/api/card/moi/connexion', ['token' => str_repeat('a', 43)])->assertStatus(429);
    }

    public function test_expired_or_malformed_links_are_refused(): void
    {
        $token = $this->requestToken('invite@exemple.ch');
        $this->travel(config('entretemps.guest.link_minutes') + 1)->minutes();
        $this->postJson('/api/card/moi/connexion', ['token' => $token])->assertUnauthorized();
        $this->postJson('/api/card/moi/connexion', ['token' => 'court'])->assertUnauthorized();
        $this->assertSame(0, Guest::query()->count());
    }

    public function test_response_is_identical_for_new_known_and_limited_addresses(): void
    {
        $this->consume($this->requestToken('connu@exemple.ch'));

        foreach (['connu@exemple.ch', 'nouveau@exemple.ch'] as $email) {
            $this->asCard()->postJson('/api/card/moi/lien', ['email' => $email])->assertOk()->assertExactJson(['ok' => true]);
        }

        // Limite par adresse : au-delà, la réponse est la même mais rien n'est envoyé.
        Mail::fake();
        foreach (range(1, 4) as $i) {
            $this->asCard()->postJson('/api/card/moi/lien', ['email' => 'limite@exemple.ch'])->assertOk()->assertExactJson(['ok' => true]);
        }
        Mail::assertSentCount(config('entretemps.guest.links_per_email'));

        $this->asCard()->postJson('/api/card/moi/lien', ['email' => 'pas-une-adresse'])->assertUnprocessable();
    }

    public function test_mail_failure_is_reported_without_detail(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));

        $this->asCard()->postJson('/api/card/moi/lien', ['email' => 'invite@exemple.ch'])
            ->assertStatus(503)->assertExactJson(['error' => 'mail_unavailable']);
    }

    public function test_leaving_closing_others_and_erasing(): void
    {
        $token1 = $this->requestToken('invite@exemple.ch');
        $phone = $this->consume($token1);
        Mail::fake();
        $laptop = $this->consume($this->requestToken('invite@exemple.ch'));
        $this->assertSame(2, GuestSession::query()->count());

        $this->asCard($phone)->postJson('/api/card/moi/sessions/fermeture')->assertOk()->assertJson(['closedSessions' => 1]);
        $this->asCard($laptop)->getJson('/api/card/moi')->assertOk()->assertJson(['identified' => false]);

        $this->asCard($phone)->deleteJson('/api/card/moi/session')->assertOk();
        $this->asCard($phone)->getJson('/api/card/moi')->assertJson(['identified' => false]);

        Mail::fake();
        $again = $this->consume($this->requestToken('invite@exemple.ch'));
        $this->asCard($again)->deleteJson('/api/card/moi')->assertOk();
        $this->assertSame(0, Guest::query()->count());
        $this->assertSame(0, GuestSession::query()->count());
    }

    public function test_two_guests_are_isolated(): void
    {
        $alice = $this->consume($this->requestToken('alice@exemple.ch'));
        Mail::fake();
        $bob = $this->consume($this->requestToken('bob@exemple.ch'));

        $aliceGuest = Guest::query()->where('email', 'alice@exemple.ch')->sole();
        $key = $aliceGuest->passkeys()->create([
            'uuid' => (string) Str::uuid7(), 'name' => 'Téléphone d’Alice', 'credential_id' => 'abc',
            'credential_hash' => hash('sha256', 'abc'), 'credential' => ['x' => 1],
        ]);

        $this->asCard($bob)->getJson('/api/card/moi')->assertJson(['email' => 'b•••@exemple.ch', 'devices' => []]);
        $this->asCard($bob)->deleteJson('/api/card/moi/cles/'.$key->uuid)->assertNotFound();
        $this->assertTrue(GuestPasskey::query()->whereKey($key->id)->exists());

        $this->asCard($alice)->getJson('/api/card/moi')->assertJsonPath('devices.0.name', 'Téléphone d’Alice')
            ->assertJsonMissingPath('devices.0.credential');

        // Bob ferme ses autres connexions : celles d'Alice restent ouvertes.
        $this->asCard($bob)->postJson('/api/card/moi/sessions/fermeture')->assertOk();
        $this->asCard($alice)->getJson('/api/card/moi')->assertJson(['identified' => true]);
    }

    public function test_sensitive_actions_from_a_tab_showing_another_notebook_are_refused(): void
    {
        // Onglet 1 affiche le carnet d'Alice ; dans l'onglet 2 (même navigateur), Bob ouvre le sien.
        $this->consume($this->requestToken('alice@exemple.ch'));
        $aliceRef = Guest::query()->where('email', 'alice@exemple.ch')->sole()->interfaceRef();
        Mail::fake();
        $bob = $this->consume($this->requestToken('bob@exemple.ch'));
        $bobGuest = Guest::query()->where('email', 'bob@exemple.ch')->sole();
        $key = $bobGuest->passkeys()->create([
            'uuid' => (string) Str::uuid7(), 'name' => 'Téléphone de Bob', 'credential_id' => 'b1',
            'credential_hash' => hash('sha256', 'b1'), 'credential' => ['x' => 1],
        ]);
        $sessions = GuestSession::query()->count();

        // L'ancien onglet (repère d'Alice) ne peut ni effacer, ni fermer les connexions, ni toucher aux appareils de Bob.
        foreach ([
            ['DELETE', '/api/card/moi'],
            ['POST', '/api/card/moi/sessions/fermeture'],
            ['DELETE', '/api/card/moi/cles/'.$key->uuid],
            ['POST', '/api/card/moi/cles/options'],
        ] as [$method, $uri]) {
            $this->asCard($bob)->withHeader('X-Carnet-Ref', $aliceRef)->json($method, $uri)
                ->assertStatus(409)->assertJson(['error' => 'guest_changed']);
            // Sans repère du tout : refusé de même.
            $this->asCard($bob)->withoutHeader('X-Carnet-Ref')->json($method, $uri)
                ->assertStatus(409)->assertJson(['error' => 'guest_changed']);
        }

        $this->assertTrue(Guest::query()->whereKey($bobGuest->id)->exists());
        $this->assertTrue(GuestPasskey::query()->whereKey($key->id)->exists());
        $this->assertSame($sessions, GuestSession::query()->count());

        // Lire sa propre identité reste possible sans repère (c'est ainsi que l'onglet apprend le changement).
        $this->asCard($bob)->withoutHeader('X-Carnet-Ref')->getJson('/api/card/moi')->assertOk()->assertJson(['email' => 'b•••@exemple.ch']);
        // Le repère seul, sans cookie de session, n'ouvre rien.
        $this->asCard()->withHeader('X-Carnet-Ref', $bobGuest->interfaceRef())->deleteJson('/api/card/moi')->assertUnauthorized();

        // Depuis le bon onglet, Bob retire bien son appareil.
        $this->asCard($bob)->deleteJson('/api/card/moi/cles/'.$key->uuid)->assertOk();
        $this->assertFalse(GuestPasskey::query()->whereKey($key->id)->exists());
    }

    public function test_device_registration_requires_an_identity_and_excludes_existing_devices(): void
    {
        $this->asCard()->postJson('/api/card/moi/cles/options')->assertUnauthorized()->assertJson(['error' => 'guest_identity_required']);

        $cookie = $this->consume($this->requestToken('invite@exemple.ch'));
        $options = $this->asCard($cookie)->postJson('/api/card/moi/cles/options')->assertOk()->json('options');

        $this->assertSame('invite@exemple.ch', $options['user']['name']);
        $this->assertSame('required', $options['authenticatorSelection']['userVerification']);
        $this->assertNotSame('', $options['challenge']);

        // Connexion par appareil : défi sans liste d'identifiants (aucune adresse révélée).
        $login = $this->asCard()->postJson('/api/card/moi/cles/connexion/options')->assertOk()->json('options');
        $this->assertSame([], $login['allowCredentials'] ?? []);
    }

    public function test_unknown_device_cannot_sign_in(): void
    {
        $this->asCard()->postJson('/api/card/moi/cles/connexion/options')->assertOk();
        $this->asCard()->postJson('/api/card/moi/cles/connexion', ['credential' => [
            'id' => 'inconnu', 'rawId' => 'aW5jb25udQ', 'type' => 'public-key',
            'response' => ['clientDataJSON' => 'e30', 'authenticatorData' => 'AA', 'signature' => 'AA', 'userHandle' => null],
        ]])->assertUnprocessable();
        $this->assertSame(0, GuestSession::query()->count());
    }

    public function test_owner_lists_and_erases_guests_under_recent_confirmation(): void
    {
        $this->consume($this->requestToken('invite@exemple.ch'));
        $guest = Guest::query()->sole();
        $admin = $this->makeAdmin();

        $this->getJson('/gestion/api/invites')->assertUnauthorized();
        $this->actingAs($admin)->getJson('/gestion/api/invites')->assertOk()
            ->assertJsonPath('guests.0.email', 'invite@exemple.ch')->assertJsonPath('guests.0.sessions', 1);

        $this->actingAs($admin)->deleteJson('/gestion/api/invites/'.$guest->uuid)->assertStatus(423);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->actingAs($admin)->deleteJson('/gestion/api/invites/'.$guest->uuid)->assertOk();
        $this->assertSame(0, Guest::query()->count());
        $this->assertSame(0, GuestSession::query()->count());
    }

    public function test_expired_items_are_purged_and_the_fallback_command_no_longer_exists(): void
    {
        $this->requestToken('invite@exemple.ch');
        $this->assertSame(1, GuestLoginLink::query()->count());

        $this->travel(2)->days();
        $this->artisan('carnet:purge')->assertSuccessful();
        $this->assertSame(0, GuestLoginLink::query()->count());
        $this->assertArrayNotHasKey('carnet:lien', Artisan::all());
    }

    public function test_guest_erasure_removes_pending_links_so_an_old_link_cannot_recreate_the_notebook(): void
    {
        $cookie = $this->consume($this->requestToken('invite@exemple.ch'));
        Mail::fake();
        $pending = $this->requestToken('invite@exemple.ch');

        $this->asCard($cookie)->deleteJson('/api/card/moi')->assertOk();

        $this->assertSame(0, GuestLoginLink::query()->where('email', 'invite@exemple.ch')->count());
        $this->assertSame(0, Guest::query()->count());
        $this->assertSame(0, GuestSession::query()->count());
        $this->bare()->postJson('/api/card/moi/connexion', ['token' => $pending])->assertUnauthorized();
        $this->assertSame(0, Guest::query()->count());
        $this->asCard($cookie)->getJson('/api/card/moi')->assertJson(['identified' => false]);
    }

    public function test_owner_erasure_removes_links_sessions_and_address(): void
    {
        $cookie = $this->consume($this->requestToken('invite@exemple.ch'));
        Mail::fake();
        $pending = $this->requestToken('invite@exemple.ch');
        $guest = Guest::query()->sole();

        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->actingAs($this->makeAdmin())->deleteJson('/gestion/api/invites/'.$guest->uuid)->assertOk();

        $this->assertSame(0, GuestLoginLink::query()->count());
        $this->assertDatabaseMissing('guests', ['email' => 'invite@exemple.ch']);
        $this->bare()->postJson('/api/card/moi/connexion', ['token' => $pending])->assertUnauthorized();
        $this->asCard($cookie)->getJson('/api/card/moi')->assertJson(['identified' => false]);
    }

    public function test_a_link_is_never_sent_through_a_logging_transport_outside_trials(): void
    {
        config(['mail.default' => 'log']);
        $this->app['env'] = 'production';

        try {
            app(GuestIdentity::class)->sendLink('invite@exemple.ch');
            $this->fail('Lien envoyé par un transport qui l’écrit en clair.');
        } catch (\RuntimeException) {
        } finally {
            $this->app['env'] = 'testing';
        }
        Mail::assertNothingSent();
        $this->assertSame(0, GuestLoginLink::query()->count());
    }

    public function test_backups_keep_guests_but_never_links_sessions_or_devices(): void
    {
        $this->assertContains('guests', ExportFormat::TABLES);
        foreach (['guest_login_links', 'guest_sessions', 'guest_passkeys'] as $table) {
            $this->assertArrayHasKey($table, ExportFormat::EXCLUDED);
            $this->assertContains($table, ExportFormat::PURGED_ON_RESTORE);
        }
        $this->assertNotContains('guests', ExportFormat::REQUIRED_TABLES_V1);
    }
}
