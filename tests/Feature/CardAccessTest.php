<?php

namespace Tests\Feature;

use App\Models\Bottle;
use App\Models\CardAccessLink;
use App\Models\CardSession;
use App\Models\Media;
use App\Services\CardAccess;
use App\Services\LinkAlreadyRevoked;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** T4, T5, T6, T7, T13 : carte privée par lien révocable. */
class CardAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
    }

    private function cardGet(string $uri, string $cookie)
    {
        return $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $cookie)->getJson($uri);
    }

    public function test_card_api_requires_a_session(): void
    {
        $this->getJson('/api/card/bottles')->assertUnauthorized()->assertJson(['error' => 'card_access_required']);
    }

    public function test_media_requires_a_session(): void
    {
        $media = Media::query()->firstOrFail();
        $this->get('/media/'.$media->uuid)->assertNotFound();
    }

    public function test_valid_link_opens_a_session(): void
    {
        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);

        $this->cardGet('/api/card/bottles', $cookie)->assertOk()->assertJsonCount(8, 'bottles');
    }

    public function test_invalid_revoked_or_malformed_tokens_open_nothing(): void
    {
        [$link, $token] = $this->newLink();
        app(CardAccess::class)->revoke($link);

        foreach ([$token, str_repeat('a', 43), '', 'court', str_repeat('x', 500)] as $candidate) {
            $this->postJson('/api/card/session', ['token' => $candidate])->assertUnauthorized();
        }
        $this->postJson('/api/card/session', ['token' => [$token]])->assertUnauthorized();

        $this->assertSame(0, CardSession::query()->count());
    }

    public function test_revocation_cuts_an_already_open_session(): void
    {
        [$link, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        $media = Media::query()->firstOrFail();

        $this->cardGet('/api/card/bottles', $cookie)->assertOk();
        $this->withUnencryptedCookie(config('entretemps.card_cookie'), $cookie)->get('/media/'.$media->uuid)->assertOk();

        app(CardAccess::class)->revoke($link);

        $this->cardGet('/api/card/bottles', $cookie)->assertUnauthorized();
        $this->withUnencryptedCookie(config('entretemps.card_cookie'), $cookie)->get('/media/'.$media->uuid)->assertNotFound();
    }

    public function test_renewal_invalidates_the_old_link_and_accepts_the_new_one(): void
    {
        [$link, $oldToken] = $this->newLink('QR du bar');
        $oldCookie = $this->openCardSession($oldToken);

        [$new, $newToken] = app(CardAccess::class)->renew($link);

        $this->postJson('/api/card/session', ['token' => $oldToken])->assertUnauthorized();
        $this->cardGet('/api/card/bottles', $oldCookie)->assertUnauthorized();
        $this->cardGet('/api/card/bottles', $this->openCardSession($newToken))->assertOk();
        $this->assertSame('QR du bar', $new->label);
        $this->assertSame($new->id, $link->fresh()->replaced_by_id);
    }

    public function test_expired_session_is_refused(): void
    {
        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        CardSession::query()->update(['expires_at' => now()->subMinute()]);

        $this->cardGet('/api/card/bottles', $cookie)->assertUnauthorized();
    }

    public function test_archiving_hides_a_bottle_even_for_an_open_session(): void
    {
        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        $bottle = Bottle::query()->firstOrFail();
        $media = $bottle->media()->firstOrFail();

        $bottle->update(['status' => Bottle::STATUS_FINISHED, 'archived_at' => now()]);

        $ids = collect($this->cardGet('/api/card/bottles', $cookie)->json('bottles'))->pluck('id');
        $this->assertNotContains($bottle->uuid, $ids);
        $this->assertCount(7, $ids);
        $this->withUnencryptedCookie(config('entretemps.card_cookie'), $cookie)->get('/media/'.$media->uuid)->assertNotFound();
    }

    public function test_media_not_marked_for_guests_is_never_served_to_the_card(): void
    {
        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        $media = Media::query()->firstOrFail();
        $media->update(['kind' => 'original', 'guest_visible' => false]);

        $this->withUnencryptedCookie(config('entretemps.card_cookie'), $cookie)->get('/media/'.$media->uuid)->assertNotFound();
    }

    public function test_admin_can_manage_links_and_download_a_qr(): void
    {
        $admin = $this->makeAdmin();

        $this->withSession(['auth.password_confirmed_at' => time()]);

        $id = $this->actingAs($admin)->postJson('/gestion/api/card-links', ['label' => 'Lien message'])
            ->assertCreated()->json('link.id');

        $this->actingAs($admin)->get("/gestion/api/card-links/{$id}/qr.svg")
            ->assertOk()->assertHeader('Content-Type', 'image/svg+xml');

        $this->actingAs($admin)->postJson("/gestion/api/card-links/{$id}/revoke")->assertOk()->assertJsonPath('link.active', false);
        $this->actingAs($admin)->get("/gestion/api/card-links/{$id}/qr.svg")->assertNotFound();
    }

    public function test_while_the_bar_access_is_active_it_is_renewed_and_no_other_is_created(): void
    {
        $this->actingAs($this->makeAdmin())->withSession(['auth.password_confirmed_at' => time()]);
        $old = $this->postJson('/gestion/api/card-links', ['label' => 'Ancien lien'])->assertCreated()->json('link.id');
        $bar = $this->postJson('/gestion/api/card-links', ['label' => 'QR du bar', 'bar' => true])->assertCreated()->json('link.id');
        $this->postJson('/gestion/api/card-links', ['label' => 'Un autre'])->assertStatus(409);
        $new = $this->postJson("/gestion/api/card-links/{$bar}/renew")->assertCreated()->json('link.id');
        $links = collect($this->getJson('/gestion/api/card-links')->json('links'))->keyBy('id');
        $this->assertSame([true, true, false], [$links[$new]['active'], $links[$new]['bar'], $links[$bar]['active']]);
        $this->assertTrue($links[$old]['active'], 'un accès antérieur n’est jamais coupé automatiquement');
    }

    public function test_only_canonical_tokens_are_well_formed(): void
    {
        [, $token] = $this->newLink();

        $this->assertTrue(CardAccess::isWellFormedToken($token));
        $this->assertFalse(CardAccess::isWellFormedToken(substr($token, 0, 42)));
        $this->assertFalse(CardAccess::isWellFormedToken($token.'A'));
        $this->assertFalse(CardAccess::isWellFormedToken($token.'='));
        $this->assertFalse(CardAccess::isWellFormedToken(strtr($token, '-_', '+/').'x'));
        $this->assertFalse(CardAccess::isWellFormedToken(' '.substr($token, 1)));
        // Dernier caractère non canonique : mêmes 32 octets, encodage différent.
        $last = $token[42];
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        $variant = substr($token, 0, 42).$alphabet[strpos($alphabet, $last) + 1 - (strpos($alphabet, $last) % 4 === 3 ? 4 : 0)];
        $this->assertFalse(CardAccess::isWellFormedToken($variant));
        $this->postJson('/api/card/session', ['token' => $variant])->assertUnauthorized();
    }

    public function test_cookie_expiry_matches_the_session_and_follows_its_extension(): void
    {
        [, $token] = $this->newLink();
        $response = $this->postJson('/api/card/session', ['token' => $token])->assertOk();
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === config('entretemps.card_cookie'));
        $session = CardSession::query()->sole();

        $this->assertEqualsWithDelta($session->expires_at->getTimestamp(), $cookie->getExpiresTime(), 60);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());

        // Deux heures plus tard, la session glisse et le cookie est réémis avec la même échéance.
        $this->travel(2)->hours();
        $renewed = $this->cardGet('/api/card/bottles', $cookie->getValue())->assertOk();
        $session->refresh();
        $newCookie = collect($renewed->headers->getCookies())->first(fn ($c) => $c->getName() === config('entretemps.card_cookie'));

        $this->assertNotNull($newCookie);
        $this->assertSame($cookie->getValue(), $newCookie->getValue());
        $this->assertEqualsWithDelta($session->expires_at->getTimestamp(), $newCookie->getExpiresTime(), 60);
        $this->assertGreaterThan($cookie->getExpiresTime(), $newCookie->getExpiresTime());
    }

    public function test_concurrent_renewal_of_the_same_link_creates_a_single_replacement(): void
    {
        [$link] = $this->newLink('QR du bar');
        // Deux requêtes ont chargé le même lien actif avant que l'une ne le renouvelle.
        $staleCopy = $link->replicate()->setRawAttributes($link->getAttributes(), true);
        $staleCopy->exists = true;

        app(CardAccess::class)->renew($link);

        $this->expectException(LinkAlreadyRevoked::class);
        try {
            app(CardAccess::class)->renew($staleCopy);
        } finally {
            $this->assertSame(1, CardAccessLink::query()->whereNull('revoked_at')->count());
            $this->assertSame(2, CardAccessLink::query()->count());
        }
    }

    public function test_renewing_a_revoked_link_through_the_api_is_refused(): void
    {
        $admin = $this->makeAdmin();
        [$link] = $this->newLink();
        $this->withSession(['auth.password_confirmed_at' => time()]);

        $this->actingAs($admin)->postJson("/gestion/api/card-links/{$link->uuid}/renew")->assertCreated();
        $this->actingAs($admin)->postJson("/gestion/api/card-links/{$link->uuid}/renew")->assertStatus(422);
        $this->assertSame(1, CardAccessLink::query()->whereNull('revoked_at')->count());
    }

    public function test_media_requests_renew_the_cookie_with_the_session(): void
    {
        [, $token] = $this->newLink();
        $value = $this->openCardSession($token);
        $media = Media::query()->where('guest_visible', true)->where('kind', 'harmonized')->firstOrFail();

        // Dans l'heure : pas de prolongation, pas de cookie réémis.
        $first = $this->withUnencryptedCookie(config('entretemps.card_cookie'), $value)->get('/media/'.$media->uuid)->assertOk();
        $this->assertNull(collect($first->headers->getCookies())->first(fn ($c) => $c->getName() === config('entretemps.card_cookie')));

        // Deux heures plus tard : la session glisse et le cookie suit, même sur une image.
        $this->travel(2)->hours();
        $renewed = $this->withUnencryptedCookie(config('entretemps.card_cookie'), $value)->get('/media/'.$media->uuid)->assertOk();
        $cookie = collect($renewed->headers->getCookies())->first(fn ($c) => $c->getName() === config('entretemps.card_cookie'));

        $this->assertNotNull($cookie);
        $this->assertSame($value, $cookie->getValue());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertEqualsWithDelta(CardSession::query()->sole()->expires_at->getTimestamp(), $cookie->getExpiresTime(), 60);
    }
}
