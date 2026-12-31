<?php

namespace Tests\Feature;

use App\Backup\ExportFormat;
use App\Mail\GuestLoginLinkMail;
use App\Models\AuditLog;
use App\Models\Guest;
use App\Models\GuestLoginLink;
use App\Models\GuestSession;
use App\Services\CardAccess;
use App\Services\GuestIdentity;
use App\Support\WriteLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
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
            ->assertOk()->assertJson(['identified' => true, 'email' => 'i•••@exemple.ch', 'hasPassword' => false, 'canSetPassword' => true])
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
        $this->travel(GuestIdentity::LINK_HOURS * 60 + 1)->minutes();
        $this->postJson('/api/card/moi/connexion', ['token' => $token])->assertUnauthorized();
        $this->postJson('/api/card/moi/connexion', ['token' => 'court'])->assertUnauthorized();
        $this->assertSame(0, Guest::query()->count());
    }

    public function test_a_new_request_replaces_the_previous_link_and_it_lives_a_day(): void
    {
        $first = $this->requestToken('invite@exemple.ch');
        $this->travel(23)->hours();
        $second = $this->requestToken('invite@exemple.ch');
        $this->postJson('/api/card/moi/connexion', ['token' => $first])->assertUnauthorized();
        $this->travel(23)->hours();
        $this->consume($second);
        $this->assertSame(1, Guest::query()->count());
        $this->postJson('/api/card/moi/connexion', ['token' => $second])->assertUnauthorized();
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

        // Alice choisit son mot de passe : celui de Bob n'en est pas affecté.
        $this->asCard($alice)->putJson('/api/card/moi/mot-de-passe', ['password' => 'alice-secret-1', 'password_confirmation' => 'alice-secret-1'])->assertOk();
        $this->asCard($bob)->getJson('/api/card/moi')->assertJson(['email' => 'b•••@exemple.ch', 'hasPassword' => false]);
        $this->asCard($alice)->getJson('/api/card/moi')->assertJson(['hasPassword' => true])->assertJsonMissingPath('password');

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
        $sessions = GuestSession::query()->count();

        // L'ancien onglet (repère d'Alice) ne peut ni effacer, ni fermer les connexions, ni choisir le mot de passe de Bob.
        $choice = ['password' => 'mot-de-passe-1', 'password_confirmation' => 'mot-de-passe-1'];
        foreach ([
            ['DELETE', '/api/card/moi'],
            ['POST', '/api/card/moi/sessions/fermeture'],
            ['PUT', '/api/card/moi/mot-de-passe'],
        ] as [$method, $uri]) {
            $this->asCard($bob)->withHeader('X-Carnet-Ref', $aliceRef)->json($method, $uri, $choice)
                ->assertStatus(409)->assertJson(['error' => 'guest_changed']);
            // Sans repère du tout : refusé de même.
            $this->asCard($bob)->withoutHeader('X-Carnet-Ref')->json($method, $uri, $choice)
                ->assertStatus(409)->assertJson(['error' => 'guest_changed']);
        }

        $this->assertTrue(Guest::query()->whereKey($bobGuest->id)->exists());
        $this->assertFalse($bobGuest->credential()->exists());
        $this->assertSame($sessions, GuestSession::query()->count());

        // Lire sa propre identité reste possible sans repère (c'est ainsi que l'onglet apprend le changement).
        $this->asCard($bob)->withoutHeader('X-Carnet-Ref')->getJson('/api/card/moi')->assertOk()->assertJson(['email' => 'b•••@exemple.ch']);
        // Le repère seul, sans cookie de session, n'ouvre rien.
        $this->asCard()->withHeader('X-Carnet-Ref', $bobGuest->interfaceRef())->deleteJson('/api/card/moi')->assertUnauthorized();

        // Depuis le bon onglet, Bob choisit bien son mot de passe.
        $this->asCard($bob)->putJson('/api/card/moi/mot-de-passe', $choice)->assertOk();
        $this->assertTrue($bobGuest->credential()->exists());
    }

    private function login(string $email, string $password): TestResponse
    {
        return $this->asCard()->postJson('/api/card/moi/connexion-mot-de-passe', ['email' => $email, 'password' => $password]);
    }

    public function test_a_password_is_chosen_after_an_email_link_then_opens_the_notebook(): void
    {
        // Sans identité : rien à choisir.
        $this->asCard()->putJson('/api/card/moi/mot-de-passe', ['password' => 'x'])->assertUnauthorized();

        $first = $this->consume($this->requestToken('Invite@Exemple.ch'));
        $this->asCard($first)->getJson('/api/card/moi')->assertJson(['hasPassword' => false, 'canSetPassword' => true]);
        $this->asCard($first)->putJson('/api/card/moi/mot-de-passe', ['password' => 'court', 'password_confirmation' => 'court'])->assertUnprocessable();
        $this->asCard($first)->putJson('/api/card/moi/mot-de-passe', ['password' => 'un-long-secret', 'password_confirmation' => 'autre-secret'])
            ->assertUnprocessable()->assertJsonValidationErrors(['password' => 'ne correspondent pas']);
        $this->asCard($first)->putJson('/api/card/moi/mot-de-passe', ['password' => 'un-long-secret', 'password_confirmation' => 'un-long-secret'])
            ->assertOk()->assertJson(['hasPassword' => true, 'canSetPassword' => false]);

        // Seule une empreinte est stockée.
        $stored = DB::table('guest_credentials')->value('password');
        $this->assertNotSame('un-long-secret', $stored);
        $this->assertTrue(Hash::check('un-long-secret', $stored));

        // Connexion sur un autre appareil : e-mail (casse indifférente) et mot de passe ; la carte reste exigée.
        $this->bare()->postJson('/api/card/moi/connexion-mot-de-passe', ['email' => 'invite@exemple.ch', 'password' => 'un-long-secret'])->assertUnauthorized();
        $response = $this->login('INVITE@exemple.ch', 'un-long-secret')->assertOk()->assertJson(['identified' => true, 'hasPassword' => true, 'canSetPassword' => true]);
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === config('entretemps.guest.cookie'));
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame(1, AuditLog::query()->where('action', 'guest.login_password')->count());

        // Hors de la fenêtre du lien, changer exige l'ancien mot de passe ; le changement ferme les autres connexions.
        $second = (string) $cookie->getValue();
        $this->travel(GuestIdentity::PASSWORD_WINDOW_MINUTES + 1)->minutes();
        $this->asCard($second)->putJson('/api/card/moi/mot-de-passe', ['password' => 'nouveau-secret', 'password_confirmation' => 'nouveau-secret'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->asCard($second)->putJson('/api/card/moi/mot-de-passe', ['password' => 'nouveau-secret', 'password_confirmation' => 'nouveau-secret', 'current_password' => 'faux-secret-0'])
            ->assertUnprocessable();
        $this->asCard($second)->putJson('/api/card/moi/mot-de-passe', ['password' => 'nouveau-secret', 'password_confirmation' => 'nouveau-secret', 'current_password' => 'un-long-secret'])
            ->assertOk();
        $this->asCard($first)->getJson('/api/card/moi')->assertJson(['identified' => false]);
        $this->login('invite@exemple.ch', 'un-long-secret')->assertUnprocessable();
        $this->login('invite@exemple.ch', 'nouveau-secret')->assertOk();
    }

    public function test_a_recent_password_proof_spares_the_old_password_once(): void
    {
        $first = $this->consume($this->requestToken('invite@exemple.ch'));
        $this->asCard($first)->putJson('/api/card/moi/mot-de-passe', ['password' => 'premier-secret', 'password_confirmation' => 'premier-secret'])->assertOk();
        $cookie = fn (TestResponse $r) => (string) collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === config('entretemps.guest.cookie'))->getValue();

        // Connecté à l'instant avec son mot de passe : rien à ressaisir, une seule fois.
        $recent = $cookie($this->login('invite@exemple.ch', 'premier-secret'));
        $this->asCard($recent)->putJson('/api/card/moi/mot-de-passe', ['password' => 'second-secret', 'password_confirmation' => 'second-secret'])
            ->assertOk()->assertJson(['canSetPassword' => false]);
        $this->asCard($recent)->putJson('/api/card/moi/mot-de-passe', ['password' => 'troisieme-secret', 'password_confirmation' => 'troisieme-secret'])
            ->assertUnprocessable()->assertJsonValidationErrors(['current_password' => 'plus récente']);

        // Une connexion plus ancienne, même encore utilisée, exige l'ancien mot de passe.
        $old = $cookie($this->login('invite@exemple.ch', 'second-secret'));
        $this->travel(GuestIdentity::PASSWORD_WINDOW_MINUTES + 1)->minutes();
        $this->asCard($old)->getJson('/api/card/moi')->assertJson(['identified' => true, 'canSetPassword' => false]);
        $this->asCard($old)->putJson('/api/card/moi/mot-de-passe', ['password' => 'troisieme-secret', 'password_confirmation' => 'troisieme-secret'])->assertUnprocessable();
    }

    public function test_the_link_window_closes_and_a_forgotten_password_is_replaced_by_a_new_link(): void
    {
        $cookie = $this->consume($this->requestToken('invite@exemple.ch'));
        $this->asCard($cookie)->putJson('/api/card/moi/mot-de-passe', ['password' => 'premier-secret', 'password_confirmation' => 'premier-secret'])->assertOk();

        // Fenêtre écoulée : plus de choix libre.
        Mail::fake();
        $again = $this->consume($this->requestToken('invite@exemple.ch'));
        $this->travel(GuestIdentity::PASSWORD_WINDOW_MINUTES + 1)->minutes();
        $this->asCard($again)->getJson('/api/card/moi')->assertJson(['canSetPassword' => false]);
        $this->asCard($again)->putJson('/api/card/moi/mot-de-passe', ['password' => 'second-secret', 'password_confirmation' => 'second-secret'])->assertUnprocessable();
        $this->travelBack();

        // Mot de passe oublié : un nouveau lien permet d'en choisir un autre sans l'ancien.
        Mail::fake();
        $forgot = $this->consume($this->requestToken('invite@exemple.ch'));
        $this->asCard($forgot)->getJson('/api/card/moi')->assertJson(['hasPassword' => true, 'canSetPassword' => true]);
        $this->asCard($forgot)->putJson('/api/card/moi/mot-de-passe', ['password' => 'second-secret', 'password_confirmation' => 'second-secret'])->assertOk();
        $this->login('invite@exemple.ch', 'premier-secret')->assertUnprocessable();
        $this->login('invite@exemple.ch', 'second-secret')->assertOk();
    }

    public function test_wrong_unknown_or_passwordless_addresses_get_the_same_answer_and_attempts_are_limited(): void
    {
        $cookie = $this->consume($this->requestToken('invite@exemple.ch'));
        $this->asCard($cookie)->putJson('/api/card/moi/mot-de-passe', ['password' => 'le-bon-secret', 'password_confirmation' => 'le-bon-secret'])->assertOk();
        Mail::fake();
        $this->consume($this->requestToken('sans-mdp@exemple.ch'));
        $sessions = GuestSession::query()->count();

        $answers = [];
        foreach (['invite@exemple.ch' => 'mauvais-secret', 'inconnu@exemple.ch' => 'le-bon-secret', 'sans-mdp@exemple.ch' => 'le-bon-secret'] as $email => $password) {
            $answers[] = $this->login($email, $password)->assertUnprocessable()->json();
        }
        $this->assertCount(1, array_unique(array_map('json_encode', $answers)));
        $this->assertSame($sessions, GuestSession::query()->count());

        // Limite par adresse : au-delà, même le bon mot de passe est refusé un moment.
        for ($i = 1; $i < GuestIdentity::PASSWORD_ATTEMPTS; $i++) {
            $this->login('invite@exemple.ch', 'mauvais-secret')->assertUnprocessable();
        }
        $this->login('invite@exemple.ch', 'le-bon-secret')->assertStatus(429)->assertJson(['error' => 'too_many_attempts']);
        $this->travel(16)->minutes();
        $this->login('invite@exemple.ch', 'le-bon-secret')->assertOk();
    }

    public function test_long_multibyte_and_hash_like_passwords_are_taken_whole_and_always_hashed(): void
    {
        $cookie = $this->consume($this->requestToken('invite@exemple.ch'));
        // 200 caractères de 2 octets (400 octets) : au-delà de toute limite de 72 octets.
        $long = str_repeat('é', 199).'a';
        $this->asCard($cookie)->putJson('/api/card/moi/mot-de-passe', ['password' => $long, 'password_confirmation' => $long])->assertOk();
        $this->login('invite@exemple.ch', str_repeat('é', 199).'b')->assertUnprocessable();
        $this->login('invite@exemple.ch', str_repeat('é', 199))->assertUnprocessable();
        $this->login('invite@exemple.ch', $long)->assertOk();
        $this->login('invite@exemple.ch', str_repeat('x', 201))->assertUnprocessable();

        // Un secret qui ressemble à une empreinte est haché comme les autres, jamais gardé tel quel.
        Mail::fake();
        $again = $this->consume($this->requestToken('invite@exemple.ch'));
        $fake = Hash::make('autre-chose');
        $this->asCard($again)->putJson('/api/card/moi/mot-de-passe', ['password' => $fake, 'password_confirmation' => $fake])->assertOk();
        $this->assertNotSame($fake, DB::table('guest_credentials')->value('password'));
        $this->login('invite@exemple.ch', 'autre-chose')->assertUnprocessable();
        $this->login('invite@exemple.ch', $fake)->assertOk();
    }

    public function test_a_session_closed_by_a_password_change_can_no_longer_choose_a_password(): void
    {
        $first = $this->consume($this->requestToken('invite@exemple.ch'));
        Mail::fake();
        $second = $this->consume($this->requestToken('invite@exemple.ch'));
        $stale = GuestSession::query()->where('session_hash', CardAccess::hash($first))->sole();

        $this->asCard($second)->putJson('/api/card/moi/mot-de-passe', ['password' => 'secret-du-second', 'password_confirmation' => 'secret-du-second'])->assertOk();

        // L'autre session (encore dans sa fenêtre de lien) a été fermée : ni par l'API, ni par le service.
        $this->asCard($first)->putJson('/api/card/moi/mot-de-passe', ['password' => 'secret-du-premier', 'password_confirmation' => 'secret-du-premier'])->assertUnauthorized();
        $guest = Guest::query()->where('email', 'invite@exemple.ch')->sole();
        $this->assertFalse(app(GuestIdentity::class)->setPassword($guest, $stale, 'secret-du-premier', null));
        $this->login('invite@exemple.ch', 'secret-du-premier')->assertUnprocessable();
        $this->login('invite@exemple.ch', 'secret-du-second')->assertOk();
    }

    public function test_password_routes_wait_for_a_restore_in_progress(): void
    {
        $cookie = $this->consume($this->requestToken('invite@exemple.ch'));
        // Verrou des écritures détenu ailleurs (restauration en cours) : 503, rien n'est écrit.
        Config::set('entretemps.write_lock_wait', 0);
        Config::set('database.connections.concurrente', config('database.connections.'.DB::getDefaultConnection()));
        $other = DB::connection('concurrente');
        $this->assertSame(1, (int) $other->selectOne('SELECT GET_LOCK(?, 0) AS ok', [WriteLock::NAME])->ok);
        try {
            $this->asCard($cookie)->putJson('/api/card/moi/mot-de-passe', ['password' => 'secret-bloque', 'password_confirmation' => 'secret-bloque'])
                ->assertStatus(503)->assertJson(['error' => 'restore_in_progress']);
            $this->login('invite@exemple.ch', 'secret-bloque')->assertStatus(503);
        } finally {
            $other->selectOne('SELECT RELEASE_LOCK(?) AS ok', [WriteLock::NAME]);
            $other->disconnect();
        }
        $this->assertSame(0, DB::table('guest_credentials')->count());
    }

    public function test_guest_passkey_routes_no_longer_exist(): void
    {
        $cookie = $this->consume($this->requestToken('invite@exemple.ch'));
        foreach (['/api/card/moi/cles/options', '/api/card/moi/cles', '/api/card/moi/cles/connexion/options', '/api/card/moi/cles/connexion'] as $uri) {
            $this->asCard($cookie)->postJson($uri)->assertNotFound();
        }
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

        $this->travel(3)->days();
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
        foreach (['guest_login_links', 'guest_sessions', 'guest_passkeys', 'guest_credentials'] as $table) {
            $this->assertArrayHasKey($table, ExportFormat::EXCLUDED);
            $this->assertContains($table, ExportFormat::PURGED_ON_RESTORE);
        }
        $this->assertNotContains('guests', ExportFormat::REQUIRED_TABLES_V1);
    }
}
