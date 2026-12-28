<?php

namespace Tests\Feature;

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

    public function test_registration_creates_nothing_before_the_single_welcome_mail_is_opened_in_the_same_browser(): void
    {
        $this->postJson('/api/card/moi/inscription', $this->registration())->assertUnauthorized();
        $this->device()->postJson('/api/card/moi/inscription', $this->registration())->assertOk()->assertExactJson(['ok' => true]);
        Mail::assertSentCount(1);
        $this->assertSame(0, Guest::query()->count());
        $pending = GuestLoginLink::query()->firstOrFail();
        $this->assertTrue(Hash::check(self::PASSWORD, $pending->password));

        // Un seul lien : il ouvre la carte et confirme l'adresse.
        $url = $this->welcomeUrl();
        $this->assertNotNull(app(CardAccess::class)->openSession($this->fragment($url, 'acces')));
        $opened = $this->device()->postJson('/api/card/moi/connexion', ['token' => $this->fragment($url, 'carnet')])->assertOk();
        $opened->assertJson(['identified' => true, 'firstName' => 'Camille', 'hasPassword' => true, 'canSetPassword' => false]);
        Mail::assertSentCount(1);
        $this->assertNull($pending->refresh()->password);
        $this->assertNull($pending->first_name);

        $this->device()->postJson('/api/card/moi/connexion-mot-de-passe', ['email' => 'invite@exemple.test', 'password' => self::PASSWORD])->assertOk();
    }

    public function test_a_registration_prepared_by_someone_else_never_sets_the_password(): void
    {
        // Usurpation : l'adresse d'autrui est inscrite avec un mot de passe connu du demandeur.
        $this->device()->postJson('/api/card/moi/inscription', $this->registration('victime@exemple.test'))->assertOk();
        $url = $this->welcomeUrl('victime@exemple.test');
        [, $token] = $this->newLink();
        $other = $this->openCardSession($token);

        $this->device(null, $other)->postJson('/api/card/moi/connexion', ['token' => $this->fragment($url, 'carnet')])->assertOk()
            ->assertJson(['firstName' => null, 'hasPassword' => false, 'canSetPassword' => true]);
        $this->device()->postJson('/api/card/moi/connexion-mot-de-passe', ['email' => 'victime@exemple.test', 'password' => self::PASSWORD])->assertUnprocessable();
    }

    public function test_registering_a_known_address_reveals_nothing_and_changes_nothing(): void
    {
        $guest = Guest::query()->create(['uuid' => (string) Str::uuid7(), 'email' => 'connu@exemple.test', 'first_name' => 'Alix']);
        $guest->credential()->create(['password' => Hash::make('mot-de-passe-initial')]);
        $this->device()->postJson('/api/card/moi/inscription', $this->registration('connu@exemple.test'))->assertOk()->assertExactJson(['ok' => true]);
        Mail::assertNotSent(GuestWelcomeMail::class);
        $url = '';
        Mail::assertSent(GuestLoginLinkMail::class, function (GuestLoginLinkMail $m) use (&$url) {
            $url = $m->url;

            return true;
        });
        $this->assertSame('', $this->fragment($url, 'acces'));
        $this->device()->postJson('/api/card/moi/connexion', ['token' => $this->fragment($url, 'carnet')])->assertOk()->assertJson(['firstName' => 'Alix']);
        $this->assertTrue(Hash::check('mot-de-passe-initial', $guest->credential()->first()->password));
    }

    public function test_registration_is_validated_and_limited_per_address(): void
    {
        foreach ([['first_name' => 'https://pub.test'], ['email' => 'pas-une-adresse'], ['password_confirmation' => 'autre'], ['password' => 'court', 'password_confirmation' => 'court']] as $bad) {
            $this->device()->postJson('/api/card/moi/inscription', $bad + $this->registration())->assertUnprocessable();
        }
        for ($i = 0; $i < 6; $i++) {
            $this->device()->postJson('/api/card/moi/inscription', $this->registration())->assertOk();
        }
        Mail::assertSentCount(config('entretemps.guest.links_per_email'));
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
        $this->assertContains(['id' => null, 'name' => 'Favori disparu', 'state' => 'removed'], array_column($data['favorites'], 'bottle'));
        $this->assertEqualsCanonicalizing(['2026-12-01', '2026-12-24', '2026-12-24'], array_column($data['tastings'], 'tastedOn'));
        $this->assertContains(['id' => null, 'name' => 'Ancienne bouteille', 'state' => 'removed'], array_column($data['tastings'], 'bottle'));

        // Un autre invité ne voit rien de ce carnet.
        $other = $this->account('b@exemple.test');
        $this->device($other)->getJson('/api/card/moi/carnet')->assertOk()->assertJsonCount(0, 'tastings');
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
        $this->device($me)->putJson('/api/card/moi/carnet/profil', ['enabled' => true])->assertOk();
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
