<?php

namespace Tests\Feature;

use App\Mail\GuestHostLinkMail;
use App\Mail\GuestLoginLinkMail;
use App\Mail\GuestWelcomeMail;
use App\Models\AnonymousReview;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\Guest;
use App\Models\GuestFavorite;
use App\Models\GuestLoginLink;
use App\Models\GuestSession;
use App\Models\GuestTasting;
use App\Models\User;
use App\Services\CardAccess;
use App\Services\GuestIdentity;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Invités sans compte (mandat du 28.12, décision 0056) : inscription, rattachement et avis anonymes. */
class GuestWithoutAccountTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'souvenirs-de-cave';

    private string $card;

    protected function setUp(): void
    {
        parent::setUp();
        config(['entretemps.guest.notebook' => true]);
        Mail::fake();
        $this->seed(DemoSeeder::class);
        [, $token] = $this->newLink();
        $this->card = $this->openCardSession($token);
    }

    private function device(?string $guestCookie = null, ?string $card = null): static
    {
        $this->unencryptedCookies = [];
        $this->withoutHeader('X-Carnet-Ref')->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $card ?? $this->card);
        if ($guestCookie !== null) {
            $this->withUnencryptedCookie(config('entretemps.guest.cookie'), $guestCookie);
            $guest = GuestSession::query()->where('session_hash', CardAccess::hash($guestCookie))->first()?->guest;
            $guest && $this->withHeader('X-Carnet-Ref', $guest->interfaceRef());
        }

        return $this;
    }

    private function account(string $email): string
    {
        $guest = Guest::query()->firstOrCreate(['email' => $email], ['uuid' => (string) Str::uuid7()]);

        return app(GuestIdentity::class)->openSession($guest)[0];
    }

    private function secret(): string
    {
        return CardAccess::newRandomToken();
    }

    private function bottle(): Bottle
    {
        return Bottle::query()->where('name', 'Glen d’Or 18 ans')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function review(array $extra = []): array
    {
        return $extra + ['key' => (string) Str::uuid(), 'secret' => $this->secret(), 'bottle' => $this->bottle()->uuid,
            'tasted_on' => '2026-12-24', 'rating' => 4, 'comment' => 'Très rond.', 'flavors' => []];
    }

    /** @return array<string, mixed> */
    private function draft(array $extra = []): array
    {
        return $extra + ['key' => (string) Str::uuid(), 'bottle' => $this->bottle()->uuid, 'name' => 'Glen d’Or 18 ans',
            'tasted_on' => '2026-12-24', 'rating' => 5, 'comment' => null, 'flavors' => []];
    }

    /** @return array<string, string> */
    private function registration(string $email = 'invite@exemple.test'): array
    {
        return ['first_name' => 'Camille', 'email' => $email, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
    }

    private function welcomeUrl(string $email = 'invite@exemple.test'): string
    {
        $url = null;
        Mail::assertSent(GuestWelcomeMail::class, function (GuestWelcomeMail $m) use ($email, &$url) {
            $url = $m->hasTo($email) ? $m->url : $url;

            return $m->hasTo($email);
        });

        return (string) $url;
    }

    private function fragment(string $url, string $key): string
    {
        parse_str((string) parse_url($url, PHP_URL_FRAGMENT), $parts);

        return (string) ($parts[$key] ?? '');
    }

    public function test_registration_opens_the_notebook_at_once_and_sends_one_informative_mail(): void
    {
        $this->postJson('/api/card/moi/inscription', $this->registration())->assertUnauthorized();
        $opened = $this->device()->postJson('/api/card/moi/inscription', $this->registration(' Invite@Exemple.test '))->assertCreated()
            ->assertJson(['identified' => true, 'firstName' => 'Camille', 'email' => 'i•••@exemple.test', 'hasPassword' => true, 'canSetPassword' => true]);
        $me = $opened->getCookie(config('entretemps.guest.cookie'), false)->getValue();
        $this->device($me)->getJson('/api/card/moi/carnet')->assertOk();

        // L'adresse n'est jamais présentée comme vérifiée.
        $guest = Guest::query()->sole();
        $this->assertNull($guest->email_verified_at);
        $this->actingAs($this->makeAdmin())->getJson('/gestion/api/invites')->assertJsonPath('guests.0.emailVerified', false);
        $this->app['auth']->forgetGuards();

        // Un seul e-mail, informatif : adresse du site, sans accès à la carte ni lien personnel.
        Mail::assertSentCount(1);
        $this->assertSame(rtrim((string) config('app.url'), '/').'/', $this->welcomeUrl());
        $text = '';
        Mail::assertSent(GuestWelcomeMail::class, function (GuestWelcomeMail $m) use (&$text) {
            $text = $m->render();

            return true;
        });
        $this->assertDoesNotMatchRegularExpression('/#(acces|carnet)=/', $text);
        $this->assertSame(0, GuestLoginLink::query()->count());

        $this->device()->postJson('/api/card/moi/connexion-mot-de-passe', ['email' => 'invite@exemple.test', 'password' => self::PASSWORD])->assertOk();
    }

    public function test_a_failed_welcome_mail_never_blocks_the_registration(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        $this->device()->postJson('/api/card/moi/inscription', $this->registration())->assertCreated();
        $this->assertSame(1, Guest::query()->count());
    }

    /** Lien demandé par le formulaire « Mot de passe oublié ? », lu dans l'e-mail envoyé. */
    private function forgottenLink(string $email): string
    {
        $this->device()->postJson('/api/card/moi/lien', ['email' => $email])->assertOk();

        $url = '';
        Mail::assertSent(GuestLoginLinkMail::class, function (GuestLoginLinkMail $m) use (&$url) {
            $url = $m->url;

            return true;
        });

        return $this->fragment($url, 'carnet');
    }

    public function test_an_unverified_address_is_never_opened_elsewhere_nor_erased_without_a_host(): void
    {
        // Quelqu'un inscrit l'adresse d'autrui avec un mot de passe qu'il connaît, sur deux appareils, et y écrit.
        $first = $this->device()->postJson('/api/card/moi/inscription', $this->registration('victime@exemple.test'))->assertCreated()
            ->getCookie(config('entretemps.guest.cookie'), false)->getValue();
        $second = $this->device()->postJson('/api/card/moi/connexion-mot-de-passe', ['email' => 'victime@exemple.test', 'password' => self::PASSWORD])->assertOk()
            ->getCookie(config('entretemps.guest.cookie'), false)->getValue();
        $review = $this->review(['comment' => 'Avis anonyme de l’autre']);
        $this->device()->postJson('/api/card/moi/avis-anonymes', $review)->assertSuccessful();
        $this->device($first)->postJson('/api/card/moi/carnet/rattachement', [
            'tastings' => [
                $this->draft(['comment' => 'Souvenir privé de l’autre']),
                $this->draft(['key' => $review['key'], 'secret' => $review['secret'], 'comment' => $review['comment']]),
            ],
            'favorites' => [['id' => $this->bottle()->uuid, 'name' => 'Glen d’Or 18 ans']],
        ])->assertOk();
        $this->device($first)->putJson('/api/card/moi/carnet/profil', ['enabled' => true, 'corrections' => ['fruite' => 5]])->assertOk();
        $old = Guest::query()->sole();
        $this->assertSame([2, 1, 1], [$old->tastings()->count(), $old->favorites()->count(), AnonymousReview::query()->count()]);

        // Le propriétaire de la boîte ouvre le lien « Mot de passe oublié » ailleurs : rien n'est ouvert, montré ni effacé.
        $token = $this->forgottenLink('victime@exemple.test');
        $r = $this->device()->postJson('/api/card/moi/connexion', ['token' => $token])->assertConflict()->assertExactJson(['error' => 'ask_host']);
        $this->assertNull($r->getCookie(config('entretemps.guest.cookie'), false));
        $this->assertNull($old->refresh()->email_verified_at);
        $this->assertSame([2, 1, 1], [$old->tastings()->count(), $old->favorites()->count(), AnonymousReview::query()->count()]);
        foreach ([$first, $second] as $open) {
            $this->device($open)->getJson('/api/card/moi')->assertJson(['identified' => true, 'hasPassword' => true]);
        }

        // L'hôte efface ce carnet : anciennes connexions fermées, l'adresse est libre et repart sans rien du précédent.
        $this->withSession(['auth.password_confirmed_at' => time()])->actingAs($this->makeAdmin())->deleteJson('/gestion/api/invites/'.$old->uuid)->assertOk();
        $this->app['auth']->forgetGuards();
        foreach ([$first, $second] as $closed) {
            $this->device($closed)->getJson('/api/card/moi')->assertExactJson(['identified' => false]);
        }
        foreach (['guest_tastings', 'guest_favorites', 'guest_profiles', 'guest_credentials', 'guest_sessions'] as $table) {
            $this->assertDatabaseMissing($table, ['guest_id' => $old->id]);
        }
        $this->assertSame(0, AnonymousReview::query()->count());
        $this->device()->postJson('/api/card/moi/connexion', ['token' => $token])->assertUnauthorized();
        $mine = $this->device()->postJson('/api/card/moi/inscription', $this->registration('victime@exemple.test'))->assertCreated()
            ->getCookie(config('entretemps.guest.cookie'), false)->getValue();
        $guest = Guest::query()->sole();
        $this->assertStringNotContainsString('de l’autre', $this->device($mine)->get('/api/card/moi/carnet/export?ref='.$guest->interfaceRef())->assertOk()->getContent());

        // Adresse prouvée : « Mot de passe oublié ? » suffit ensuite sur n'importe quel appareil, sans rien fermer.
        $guest->forceFill(['email_verified_at' => now()])->save();
        $this->device()->postJson('/api/card/moi/connexion', ['token' => $this->issueLink('victime@exemple.test')])->assertOk()->assertJson(['firstName' => 'Camille']);
        $this->device($mine)->getJson('/api/card/moi')->assertJson(['identified' => true]);
    }

    public function test_a_forgotten_password_link_opened_where_the_notebook_is_open_keeps_everything(): void
    {
        $me = $this->device()->postJson('/api/card/moi/inscription', $this->registration())->assertCreated()
            ->getCookie(config('entretemps.guest.cookie'), false)->getValue();
        $elsewhere = $this->device()->postJson('/api/card/moi/connexion-mot-de-passe', ['email' => 'invite@exemple.test', 'password' => self::PASSWORD])->assertOk()
            ->getCookie(config('entretemps.guest.cookie'), false)->getValue();
        $this->device($me)->postJson('/api/card/moi/carnet/rattachement', ['tastings' => [$this->draft(['comment' => 'À garder'])], 'favorites' => []])->assertOk();

        $token = $this->forgottenLink('invite@exemple.test');
        $r = $this->device($me)->postJson('/api/card/moi/connexion', ['token' => $token])->assertOk()
            ->assertJson(['firstName' => 'Camille', 'hasPassword' => true]);
        $now = $r->getCookie(config('entretemps.guest.cookie'), false)->getValue();
        $this->device($now)->getJson('/api/card/moi/carnet')->assertOk()->assertJsonPath('tastings.0.comment', 'À garder');
        $this->device($elsewhere)->getJson('/api/card/moi')->assertExactJson(['identified' => false]);

        $this->assertNotNull(Guest::query()->sole()->email_verified_at);
    }

    public function test_a_session_of_another_notebook_or_an_expired_one_never_opens_an_unverified_notebook(): void
    {
        $identity = app(GuestIdentity::class);
        foreach (['autre', 'expiree'] as $case) {
            $email = "{$case}@exemple.test";
            $guest = Guest::query()->create(['uuid' => (string) Str::uuid7(), 'email' => $email]);
            [$held, $session] = $identity->openSession($guest);
            if ($case === 'autre') {
                $held = $this->account('tiers@exemple.test');
            } else {
                $session->forceFill(['expires_at' => now()->subMinute()])->save();
            }
            $this->assertFalse($identity->consume($this->issueLink($email), $held), $case);
            $this->assertNull($guest->refresh()->email_verified_at);
        }
        $this->assertTrue(Guest::query()->where('email', 'tiers@exemple.test')->exists());
    }

    private function issueLink(string $email): string
    {
        $token = $this->secret();
        GuestLoginLink::query()->create(['email' => $email, 'token_hash' => CardAccess::hash($token), 'expires_at' => now()->addMinutes(5)]);

        return $token;
    }

    private function hostLink(string $email): string
    {
        $url = '';
        Mail::assertSent(GuestHostLinkMail::class, function (GuestHostLinkMail $m) use ($email, &$url) {
            $url = $m->hasTo($email) ? $m->url : $url;

            return $m->hasTo($email);
        });

        return $this->fragment($url, 'carnet');
    }

    public function test_a_host_corrects_the_address_and_the_guest_gets_the_whole_notebook_back(): void
    {
        $me = $this->device()->postJson('/api/card/moi/inscription', $this->registration('faute@exemple.test'))->assertCreated()
            ->getCookie(config('entretemps.guest.cookie'), false)->getValue();
        $this->device($me)->postJson('/api/card/moi/carnet/rattachement', ['tastings' => [$this->draft(['comment' => 'À garder'])], 'favorites' => []])->assertOk();
        $guest = Guest::query()->sole();
        $uri = "/gestion/api/invites/{$guest->uuid}/lien";
        $old = $this->issueLink('faute@exemple.test');

        $this->postJson($uri, ['email' => 'juste@exemple.test'])->assertUnauthorized();
        $this->actingAs($this->makeAdmin())->postJson($uri, ['email' => 'juste@exemple.test'])->assertStatus(423);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->postJson($uri, ['email' => 'pas-une-adresse'])->assertUnprocessable();
        $this->postJson($uri, ['email' => 'typo@exemple.test'])->assertOk();
        $this->postJson($uri, ['email' => ' Juste@Exemple.test '])->assertOk()->assertExactJson(['ok' => true]);
        $this->getJson('/gestion/api/invites')->assertJsonPath('guests.0.email', 'faute@exemple.test')->assertJsonPath('guests.0.pendingLink', 'juste@exemple.test');
        $this->app['auth']->forgetGuards();

        // Rien ne change avant l'ouverture ; l'envoi précédent est annulé.
        $this->device($me)->getJson('/api/card/moi/carnet')->assertOk()->assertJsonCount(1, 'tastings');
        $this->device()->postJson('/api/card/moi/connexion', ['token' => $this->hostLink('typo@exemple.test')])->assertUnauthorized();

        // Ouvert sur un appareil inconnu, sans carnet ouvert : tout est là, à la nouvelle adresse.
        $token = $this->hostLink('juste@exemple.test');
        $r = $this->device()->postJson('/api/card/moi/connexion', ['token' => $token])->assertOk()
            ->assertJson(['firstName' => 'Camille', 'email' => 'j•••@exemple.test', 'hasPassword' => false, 'canSetPassword' => true]);
        $now = $r->getCookie(config('entretemps.guest.cookie'), false)->getValue();
        $this->assertSame([$guest->uuid, 'juste@exemple.test'], [Guest::query()->sole()->uuid, Guest::query()->sole()->email]);
        $this->device($now)->getJson('/api/card/moi/carnet')->assertOk()->assertJsonPath('tastings.0.comment', 'À garder');

        // Anciens accès annulés, lien à usage unique.
        $this->device($me)->getJson('/api/card/moi')->assertExactJson(['identified' => false]);
        foreach (['faute@exemple.test', 'juste@exemple.test'] as $email) {
            $this->device()->postJson('/api/card/moi/connexion-mot-de-passe', ['email' => $email, 'password' => self::PASSWORD])->assertUnprocessable();
        }
        foreach ([$token, $old] as $dead) {
            $this->device()->postJson('/api/card/moi/connexion', ['token' => $dead])->assertUnauthorized();
        }
    }

    public function test_a_host_link_never_merges_two_notebooks_expires_and_leaves_nothing_when_the_mail_fails(): void
    {
        $identity = app(GuestIdentity::class);
        $this->account('un@exemple.test');
        $this->account('deux@exemple.test');
        $one = Guest::query()->where('email', 'un@exemple.test')->sole();
        $uri = "/gestion/api/invites/{$one->uuid}/lien";
        $this->withSession(['auth.password_confirmed_at' => time()])->actingAs($this->makeAdmin());
        $this->postJson($uri, ['email' => 'Deux@exemple.test'])->assertUnprocessable()->assertJsonValidationErrors('email');
        Mail::assertNothingSent();

        // L'adresse ouvre son propre carnet entre l'envoi et l'ouverture : refus, les deux restent intacts.
        $this->postJson($uri, ['email' => 'libre@exemple.test'])->assertOk();
        $this->account('libre@exemple.test');
        $this->assertNull($identity->consume($this->hostLink('libre@exemple.test')));
        $this->assertSame('un@exemple.test', $one->refresh()->email);

        $this->postJson($uri, ['email' => 'un@exemple.test'])->assertOk();
        $this->travel(GuestIdentity::HOST_LINK_HOURS * 60 + 1)->minutes();
        $this->assertNull($identity->consume($this->hostLink('un@exemple.test')));

        GuestLoginLink::query()->delete();
        $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        $this->postJson($uri, ['email' => 'un@exemple.test'])->assertStatus(503);
        $this->assertSame(0, GuestLoginLink::query()->count());
    }

    public function test_registering_a_known_address_opens_nothing_attaches_nothing_and_changes_nothing(): void
    {
        $guest = Guest::query()->create(['uuid' => (string) Str::uuid7(), 'email' => 'connu@exemple.test', 'first_name' => 'Alix']);
        $guest->credential()->create(['password' => Hash::make('mot-de-passe-initial')]);
        $r = $this->device()->postJson('/api/card/moi/inscription', $this->registration('Connu@exemple.test'))->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertNull($r->getCookie(config('entretemps.guest.cookie'), false));
        Mail::assertNothingSent();
        $this->assertSame(0, GuestSession::query()->count());
        $this->assertSame('Alix', $guest->refresh()->first_name);
        $this->assertTrue(Hash::check('mot-de-passe-initial', $guest->credential()->first()->password));
    }

    public function test_registration_is_validated_and_limited_even_when_refused(): void
    {
        foreach ([['first_name' => 'https://pub.test'], ['email' => 'pas-une-adresse'], ['password_confirmation' => 'autre'], ['password' => 'court', 'password_confirmation' => 'court']] as $bad) {
            $this->device()->postJson('/api/card/moi/inscription', $bad + $this->registration())->assertUnprocessable();
        }
        $this->device()->postJson('/api/card/moi/inscription', $this->registration())->assertCreated();
        // Adresses déjà connues : chaque essai compte, ce qui borne la recherche d'adresses inscrites.
        for ($i = 1; $i < config('entretemps.guest.registrations_per_access'); $i++) {
            $this->device()->postJson('/api/card/moi/inscription', $this->registration())->assertUnprocessable();
        }
        $this->device()->postJson('/api/card/moi/inscription', $this->registration('autre@exemple.test'))->assertTooManyRequests();
        $this->assertSame(1, Guest::query()->count());

        config(['entretemps.guest.registrations_per_day' => 1]);
        [, $token] = $this->newLink();
        $this->device(null, $this->openCardSession($token))->postJson('/api/card/moi/inscription', $this->registration('autre@exemple.test'))->assertTooManyRequests();
    }

    public function test_the_profile_is_on_and_seen_by_the_hosts_from_the_registration_until_it_is_turned_off(): void
    {
        $me = $this->device()->postJson('/api/card/moi/inscription', $this->registration())->assertCreated()
            ->getCookie(config('entretemps.guest.cookie'), false)->getValue();
        $this->device($me)->getJson('/api/card/moi/carnet/profil')->assertOk()->assertJson(['enabled' => true, 'shared' => true]);
        $admin = $this->makeAdmin();
        $seen = function (int $n) use ($admin) {
            $this->actingAs($admin)->getJson('/gestion/api/avis')->assertOk()->assertJsonCount($n, 'profiles');
            $this->app['auth']->forgetGuards();
        };
        $seen(1);
        // Décision 0094 : une page ancienne qui veut couper le partage est invitée à se recharger ; seul l'arrêt du profil le retire.
        $this->device($me)->putJson('/api/card/moi/carnet/profil', ['enabled' => true, 'shared' => false])->assertUnprocessable()->assertJsonValidationErrors(['shared' => 'Recharge la page']);
        $this->device($me)->putJson('/api/card/moi/carnet/profil', ['enabled' => true, 'corrections' => ['fruite' => 2]])->assertOk()->assertJson(['shared' => true]);
        $seen(1);
        $this->device($me)->putJson('/api/card/moi/carnet/profil', ['enabled' => false])->assertOk()->assertExactJson(['enabled' => false]);
        $this->device($me)->getJson('/api/card/moi/carnet/profil')->assertExactJson(['enabled' => false]);
        $seen(0);
        // Réactivé par une page ancienne : jamais montré contre sa promesse, ni sans annonce.
        $this->device($me)->putJson('/api/card/moi/carnet/profil', ['enabled' => true, 'shared' => false])->assertUnprocessable();
        $this->device($me)->getJson('/api/card/moi/carnet/profil')->assertExactJson(['enabled' => false]);
        // Réactivé en connaissance de cause : de nouveau visible.
        $this->device($me)->putJson('/api/card/moi/carnet/profil', ['enabled' => true, 'informed' => true])->assertOk()->assertJson(['shared' => true]);
        $seen(1);
    }

    /** Décision 0094 : un profil gardé privé avant cette règle n'est montré qu'après un geste explicite. */
    public function test_a_profile_kept_private_before_is_shown_only_after_an_explicit_act(): void
    {
        $me = $this->account('a@exemple.test');
        Guest::query()->firstOrFail()->profile()->updateOrCreate([], ['enabled' => true, 'shared' => false]);
        $url = '/api/card/moi/carnet/profil';
        $this->device($me)->putJson($url, ['enabled' => true, 'corrections' => ['fruite' => 2], 'informed' => true])->assertOk()->assertJson(['shared' => false]);
        $this->device($me)->putJson($url, ['enabled' => true, 'shared' => false])->assertOk()->assertJson(['shared' => false]);
        $admin = $this->makeAdmin();
        $this->actingAs($admin)->getJson('/gestion/api/avis')->assertOk()->assertJsonCount(0, 'profiles');
        $this->app['auth']->forgetGuards();
        $this->device($me)->putJson($url, ['enabled' => true, 'shared' => true, 'corrections' => ['fruite' => 2]])->assertOk()->assertJson(['shared' => true]);
        $this->actingAs($admin)->getJson('/gestion/api/avis')->assertOk()->assertJsonCount(1, 'profiles');
    }

    public function test_an_anonymous_review_is_sent_once_updated_and_withdrawn_only_with_its_secret(): void
    {
        $r = $this->review();
        $this->postJson('/api/card/moi/avis-anonymes', $r)->assertUnauthorized();
        $this->device()->postJson('/api/card/moi/avis-anonymes', $r)->assertCreated()->assertExactJson(['ok' => true]);
        // Réponse perdue : même envoi, aucun doublon.
        $this->device()->postJson('/api/card/moi/avis-anonymes', $r)->assertOk();
        $this->assertSame(1, AnonymousReview::query()->count());
        $this->device()->postJson('/api/card/moi/avis-anonymes', ['secret' => $this->secret()] + $r)->assertNotFound();

        $row = AnonymousReview::query()->firstOrFail();
        $this->assertNotSame($r['secret'], $row->secret_hash);
        $this->assertSame([], array_intersect(array_keys($row->getAttributes()), ['guest_id', 'ip', 'card_session_id', 'email']));

        $url = '/api/card/moi/avis-anonymes/'.$r['key'];
        $this->device()->putJson($url, ['secret' => $this->secret(), 'rating' => 1] + $r)->assertNotFound();
        $this->device()->putJson($url, ['rating' => 2] + $r)->assertOk();
        $this->assertSame(2, $row->refresh()->rating);
        $this->device()->deleteJson($url, ['secret' => $this->secret()])->assertNotFound();
        $this->device()->deleteJson($url, ['secret' => $r['secret']])->assertOk();
        $this->assertSame(0, AnonymousReview::query()->count());
    }

    public function test_anonymous_reviews_need_content_a_bottle_on_the_card_and_respect_daily_caps(): void
    {
        $this->device()->postJson('/api/card/moi/avis-anonymes', $this->review(['rating' => null, 'comment' => ' ']))->assertUnprocessable();
        $hidden = $this->bottle();
        $hidden->forceFill(['status' => Bottle::STATUS_FINISHED])->save();
        $this->device()->postJson('/api/card/moi/avis-anonymes', $this->review())->assertNotFound();
        $hidden->forceFill(['status' => Bottle::STATUS_AVAILABLE])->save();

        config(['entretemps.guest.anonymous_per_session_per_day' => 2, 'entretemps.guest.anonymous_per_day' => 3]);
        $first = $this->review();
        $this->device()->postJson('/api/card/moi/avis-anonymes', $first)->assertCreated();
        $this->device()->postJson('/api/card/moi/avis-anonymes', $this->review())->assertCreated();
        $this->device()->postJson('/api/card/moi/avis-anonymes', $this->review())->assertTooManyRequests();
        // Un envoi répété n'est pas un nouvel avis.
        $this->device()->postJson('/api/card/moi/avis-anonymes', $first)->assertOk();
        // Une autre session de carte reste soumise au plafond commun.
        [, $token] = $this->newLink();
        $other = $this->openCardSession($token);
        $this->device(null, $other)->postJson('/api/card/moi/avis-anonymes', $this->review())->assertCreated();
        $this->device(null, $other)->postJson('/api/card/moi/avis-anonymes', $this->review())->assertTooManyRequests();
    }

    public function test_drafts_are_attached_once_with_their_dates_and_several_ratings(): void
    {
        $me = $this->account('a@exemple.test');
        $payload = ['tastings' => [$this->draft(['tasted_on' => '2026-12-01']), $this->draft(['rating' => 2]),
            $this->draft(['bottle' => (string) Str::uuid(), 'name' => 'Ancienne bouteille', 'rating' => null, 'flavors' => ['saveur-retiree']])],
            'favorites' => [['id' => $this->bottle()->uuid, 'name' => 'Glen d’Or 18 ans'], ['id' => (string) Str::uuid(), 'name' => 'Favori disparu']]];

        $this->device()->postJson('/api/card/moi/carnet/rattachement', $payload)->assertUnauthorized();
        $this->device($me)->postJson('/api/card/moi/carnet/rattachement', $payload)->assertOk();
        $this->device($me)->postJson('/api/card/moi/carnet/rattachement', $payload)->assertOk();

        $data = $this->device($me)->getJson('/api/card/moi/carnet')->assertOk()->json();
        $this->assertCount(3, $data['tastings']);
        $this->assertCount(2, $data['favorites']);
        $this->assertContains(['id' => null, 'key' => null, 'name' => 'Favori disparu', 'state' => 'removed'], array_column($data['favorites'], 'bottle'));
        $this->assertEqualsCanonicalizing(['2026-12-01', '2026-12-24', '2026-12-24'], array_column($data['tastings'], 'tastedOn'));
        $this->assertContains(['id' => null, 'key' => null, 'name' => 'Ancienne bouteille', 'state' => 'removed'], array_column($data['tastings'], 'bottle'));

        // Un autre invité ne voit rien de ce carnet.
        $other = $this->account('b@exemple.test');
        $this->device($other)->getJson('/api/card/moi/carnet')->assertOk()->assertJsonCount(0, 'tastings');
    }

    /** Réponse perdue, puis correction jamais arrivée : au rattachement, l'avis sans nom et le souvenir disent la même chose. */
    public function test_an_attached_review_follows_the_memory_kept_on_the_device(): void
    {
        $r = $this->review(['rating' => 5, 'comment' => 'Premier jet']);
        $this->device()->postJson('/api/card/moi/avis-anonymes', $r)->assertCreated();
        $me = $this->account('a@exemple.test');
        $mine = $this->draft(['key' => $r['key'], 'secret' => $r['secret'], 'bottle' => $r['bottle'], 'rating' => 2, 'comment' => 'Corrigé']);
        $this->device($me)->postJson('/api/card/moi/carnet/rattachement', ['tastings' => [$mine], 'favorites' => []])->assertOk();
        $review = AnonymousReview::query()->sole();
        $this->assertSame([2, 'Corrigé'], [$review->rating, $review->comment]);
        $this->assertTrue(GuestTasting::query()->sole()->shared_anonymously);
    }

    public function test_an_uuid_off_the_card_is_never_resolved_by_the_attachment(): void
    {
        $hidden = $this->bottle();
        $hidden->forceFill(['status' => Bottle::STATUS_FINISHED])->save();
        $me = $this->account('a@exemple.test');
        $this->device($me)->postJson('/api/card/moi/carnet/rattachement', ['tastings' => [$this->draft(['name' => 'Nom gardé'])], 'favorites' => [['id' => $hidden->uuid, 'name' => 'Favori gardé']]])->assertOk();
        $this->assertNull(GuestTasting::query()->firstOrFail()->bottle_id);
        $this->assertNull(GuestFavorite::query()->firstOrFail()->bottle_id);
        $this->device($me)->getJson('/api/card/moi/carnet')->assertJsonPath('tastings.0.bottle.name', 'Nom gardé')
            ->assertJsonCount(1, 'favorites')->assertJsonPath('favorites.0.bottle.name', 'Favori gardé')->assertJsonPath('favorites.0.bottle.id', null);
    }

    public function test_a_favorite_is_never_lost_nor_duplicated_when_its_bottle_leaves_or_returns_to_the_card(): void
    {
        $bottle = $this->bottle();
        $me = $this->account('a@exemple.test');
        $attach = fn (string $who) => $this->device($who)->postJson('/api/card/moi/carnet/rattachement', ['tastings' => [], 'favorites' => [['id' => $bottle->uuid, 'name' => 'Nom gardé']]])->assertOk();

        // Première réponse perdue, puis la bouteille quitte la carte : le nouvel essai ne crée rien.
        $attach($me);
        $bottle->forceFill(['status' => Bottle::STATUS_FINISHED])->save();
        $attach($me);
        $this->assertSame(1, GuestFavorite::query()->count());

        // Sortie de la carte avant le premier rattachement, puis revenue : un seul favori aussi.
        $other = $this->account('b@exemple.test');
        $attach($other);
        $bottle->forceFill(['status' => Bottle::STATUS_AVAILABLE])->save();
        $attach($other);
        $this->device($other)->getJson('/api/card/moi/carnet')->assertJsonCount(1, 'favorites')->assertJsonPath('favorites.0.bottle.name', 'Nom gardé');

        // Déjà enregistré dans le carnet : il garde sa visibilité, sans doublon.
        $third = $this->account('c@exemple.test');
        $this->device($third)->putJson('/api/card/moi/carnet/favoris/'.$bottle->uuid)->assertOk();
        $attach($third);
        $this->device($third)->getJson('/api/card/moi/carnet')->assertJsonCount(1, 'favorites')->assertJsonPath('favorites.0.isPrivate', false);
    }

    public function test_attached_memories_stay_private_for_the_hosts_everywhere(): void
    {
        $me = $this->account('a@exemple.test');
        $sent = $this->review(['comment' => 'Avis envoyé']);
        $this->device()->postJson('/api/card/moi/avis-anonymes', $sent)->assertCreated();
        $this->device($me)->postJson('/api/card/moi/carnet/rattachement', [
            'tastings' => [$this->draft(['comment' => 'Souvenir privé']), $this->draft(['key' => $sent['key'], 'secret' => $sent['secret'], 'comment' => 'Avis envoyé'])],
            'favorites' => [['id' => $this->bottle()->uuid, 'name' => 'Glen d’Or 18 ans']],
        ])->assertOk();
        $this->device($me)->putJson('/api/card/moi/carnet/profil', ['enabled' => true, 'shared' => true])->assertOk();
        $data = $this->device($me)->getJson('/api/card/moi/carnet')->assertJsonPath('favorites.0.isPrivate', true)->json();
        $this->assertSame([true, true], array_column($data['tastings'], 'isPrivate'));
        // Modifier un souvenir privé ne le publie pas.
        $private = collect($data['tastings'])->firstWhere('sharedAnonymously', false);
        $this->device($me)->putJson('/api/card/moi/carnet/degustations/'.$private['id'], ['tasted_on' => '2026-12-24', 'rating' => 5, 'comment' => 'Souvenir privé modifié'])->assertOk();

        $admin = $this->makeAdmin();
        $guest = Guest::query()->firstOrFail();
        foreach (['', '?invite='.$guest->uuid, '?bouteille='.$this->bottle()->uuid] as $filter) {
            $r = $this->actingAs($admin)->getJson('/gestion/api/avis'.$filter)->assertOk()->assertJsonCount(0, 'tastings')->assertJsonCount(0, 'favorites');
            $this->assertStringNotContainsString('Souvenir privé', $r->getContent());
            foreach ($r->json('profiles') as $profile) {
                $this->assertStringNotContainsString('Glen d’Or', json_encode($profile, JSON_UNESCAPED_UNICODE));
            }
        }
        $this->actingAs($admin)->getJson('/gestion/api/avis')->assertJsonCount(1, 'anonymous')->assertJsonCount(1, 'profiles');
        $this->actingAs($admin)->getJson('/gestion/api/statistiques')->assertOk()
            ->assertJsonPath('guests.kpis.tastings.count', 1)->assertJsonPath('guests.kpis.guests.count', 0)->assertJsonPath('guests.kpis.favorites.count', 0);
        $this->app['auth']->forgetGuards();

        // Une dégustation enregistrée ensuite, une fois connecté, suit la règle habituelle.
        $this->device($me)->postJson('/api/card/moi/carnet/degustations', ['bottle' => $this->bottle()->uuid, 'client_key' => (string) Str::uuid(), 'tasted_on' => '2026-12-25', 'rating' => 3])->assertCreated();
        $this->actingAs($admin)->getJson('/gestion/api/avis')->assertJsonCount(1, 'tastings')->assertJsonPath('tastings.0.rating', 3);
    }

    public function test_a_review_sent_anonymously_stays_anonymous_and_unique_once_attached(): void
    {
        $r = $this->review();
        $this->device()->postJson('/api/card/moi/avis-anonymes', $r)->assertCreated();
        $me = $this->account('a@exemple.test');
        $draft = $this->draft(['key' => $r['key'], 'secret' => $r['secret'], 'rating' => 4]);
        $this->device($me)->postJson('/api/card/moi/carnet/rattachement', ['tastings' => [$draft], 'favorites' => []])->assertOk();

        $admin = $this->makeAdmin();
        $reviews = $this->actingAs($admin)->getJson('/gestion/api/avis')->assertOk()->assertJsonCount(1, 'anonymous')->assertJsonCount(0, 'tastings');
        $this->assertStringNotContainsString($r['key'], $reviews->getContent());
        $guest = Guest::query()->firstOrFail();
        $this->actingAs($admin)->getJson('/gestion/api/avis?invite='.$guest->uuid)->assertJsonCount(0, 'anonymous')->assertJsonCount(0, 'tastings');
        $this->app['auth']->forgetGuards();

        // Un autre carnet ne peut pas s'approprier l'avis, même avec la clé et le secret.
        $other = $this->account('b@exemple.test');
        $this->device($other)->postJson('/api/card/moi/carnet/rattachement', ['tastings' => [$draft], 'favorites' => []])->assertOk();
        $this->assertSame(1, GuestTasting::query()->whereNotNull('anonymous_review_id')->count());

        // Modification puis suppression depuis le carnet : l'avis transmis suit.
        $id = $this->device($me)->getJson('/api/card/moi/carnet')->assertJsonPath('tastings.0.sharedAnonymously', true)->json('tastings.0.id');
        $this->device($me)->putJson('/api/card/moi/carnet/degustations/'.$id, ['tasted_on' => '2026-12-24', 'rating' => 1])->assertOk();
        $this->assertSame(1, AnonymousReview::query()->firstOrFail()->rating);
        $this->device($me)->deleteJson('/api/card/moi/avis-anonymes/'.$r['key'], ['secret' => $r['secret']])->assertConflict();
        $this->device($me)->deleteJson('/api/card/moi/carnet/degustations/'.$id)->assertOk();
        $this->assertSame(0, AnonymousReview::query()->count());
    }

    public function test_erasing_the_notebook_removes_its_anonymous_reviews_only(): void
    {
        $mine = $this->review();
        $foreign = $this->review();
        $this->device()->postJson('/api/card/moi/avis-anonymes', $mine)->assertCreated();
        $this->device()->postJson('/api/card/moi/avis-anonymes', $foreign)->assertCreated();
        $me = $this->account('a@exemple.test');
        $this->device($me)->postJson('/api/card/moi/carnet/rattachement', ['tastings' => [$this->draft(['key' => $mine['key'], 'secret' => $mine['secret']])], 'favorites' => []])->assertOk();
        $this->device($me)->deleteJson('/api/card/moi')->assertOk();
        $this->assertSame([$foreign['key']], AnonymousReview::query()->pluck('client_key')->all());
    }

    public function test_hosts_can_remove_an_abusive_review_without_revealing_its_author(): void
    {
        $r = $this->review();
        $this->device()->postJson('/api/card/moi/avis-anonymes', $r)->assertCreated();
        $me = $this->account('a@exemple.test');
        $this->device($me)->postJson('/api/card/moi/carnet/rattachement', ['tastings' => [$this->draft(['key' => $r['key'], 'secret' => $r['secret']])], 'favorites' => []])->assertOk();
        $uuid = AnonymousReview::query()->value('uuid');

        $this->deleteJson('/gestion/api/avis/anonymes/'.$uuid)->assertUnauthorized();
        $admin = $this->makeAdmin();
        $this->assertInstanceOf(User::class, $admin);
        $this->actingAs($admin)->deleteJson('/gestion/api/avis/anonymes/'.$uuid)->assertOk();
        $this->assertTrue(AuditLog::query()->where('action', 'guest.anonymous_review_removed')->exists());
        // La dégustation reste dans le carnet, toujours sans identité côté gestion.
        $this->assertSame(1, GuestTasting::query()->count());
        $this->actingAs($admin)->getJson('/gestion/api/avis')->assertJsonCount(0, 'tastings')->assertJsonCount(0, 'anonymous');
    }

    public function test_nothing_exists_while_the_notebook_is_disabled(): void
    {
        config(['entretemps.guest.notebook' => false]);
        $this->device()->postJson('/api/card/moi/inscription', $this->registration())->assertNotFound();
        $this->device()->postJson('/api/card/moi/avis-anonymes', $this->review())->assertNotFound();
    }
}
