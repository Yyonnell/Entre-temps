<?php

namespace Tests\Feature;

use App\Models\Bottle;
use App\Models\CardSession;
use App\Models\Media;
use App\Services\CardAccess;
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

        $id = $this->actingAs($admin)->postJson('/gestion/api/card-links', ['label' => 'Lien message'])
            ->assertCreated()->json('link.id');

        $this->actingAs($admin)->get("/gestion/api/card-links/{$id}/qr.svg")
            ->assertOk()->assertHeader('Content-Type', 'image/svg+xml');

        $this->actingAs($admin)->postJson("/gestion/api/card-links/{$id}/revoke")->assertOk()->assertJsonPath('link.active', false);
        $this->actingAs($admin)->get("/gestion/api/card-links/{$id}/qr.svg")->assertNotFound();
    }
}
