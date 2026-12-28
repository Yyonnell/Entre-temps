<?php

namespace Tests\Feature;

use App\Http\Controllers\Gestion\PasskeyController;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\Host;
use App\Models\User;
use App\Support\PasskeyCeremony;
use App\Support\RecentAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passkeys\Passkey;
use Tests\Support\SoftAuthenticator;
use Tests\TestCase;

/**
 * Sous-lot 1a+ : connexion de l'administrateur par clé d'accès seule,
 * récupération par mot de passe + TOTP, codes de secours ou console.
 * Tests de recette 1 à 6 de l'intégration du CDC v0.16 (§ 6), hors appareils réels.
 */
class PasskeyAdminTest extends TestCase
{
    use RefreshDatabase;

    private function authenticator(): SoftAuthenticator
    {
        return new SoftAuthenticator(config('passkeys.allowed_origins')[0], config('passkeys.relying_party_id'));
    }

    /** Inscrit une clé pour `$admin` (confirmation forte simulée) et renvoie l'authentificateur. */
    private function registerPasskey(User $admin, string $name = 'iPhone'): SoftAuthenticator
    {
        $device = $this->authenticator();
        $this->actingAs($admin)->withSession([RecentAuth::CONFIRMED => time(), RecentAuth::STRONG => time()]);

        $options = $this->postJson('/gestion/api/passkeys/options')->assertOk()->json('options');
        $this->postJson('/gestion/api/passkeys', ['name' => $name, 'credential' => $device->create($options)])->assertCreated();

        return $device;
    }

    private function loginWithPasskey(SoftAuthenticator $device, array $overrides = []): TestResponse
    {
        $this->clearPasskeyLimiter();
        $options = $this->getJson('/gestion/passkeys/login/options')->assertOk()->json('options');

        return $this->postJson('/gestion/passkeys/login', [
            'credential' => $device->get($options, ...$overrides),
        ]);
    }

    /** Clé du limiteur nommé « passkey », telle que la calcule le middleware throttle. */
    private function clearPasskeyLimiter(): void
    {
        RateLimiter::clear(md5('passkey'.'passkey|127.0.0.1'));
    }

    private function logoutLocally(): void
    {
        auth()->guard('web')->logout();
        $this->flushSession();
    }

    public function test_package_default_routes_are_not_exposed(): void
    {
        $admin = $this->makeAdmin();

        $this->getJson('/passkeys/login/options')->assertNotFound();
        $this->postJson('/passkeys/login')->assertNotFound();
        $this->actingAs($admin)->getJson('/user/passkeys/options')->assertNotFound();
        $this->actingAs($admin)->postJson('/user/passkeys')->assertNotFound();
        $this->actingAs($admin)->getJson('/passkeys/confirm/options')->assertNotFound();
    }

    public function test_registration_requires_full_session_and_strong_recent_confirmation(): void
    {
        $admin = $this->makeAdmin();

        // Sans session : refus.
        $this->postJson('/gestion/api/passkeys/options')->assertUnauthorized();

        // Session sans confirmation récente : refus.
        $this->actingAs($admin)->postJson('/gestion/api/passkeys/options')
            ->assertStatus(423)->assertJsonPath('error', 'strong_confirmation_required');

        // Confirmation par clé d'accès seulement (pas de mot de passe + TOTP) : refus.
        $this->actingAs($admin)->withSession([RecentAuth::CONFIRMED => time()])
            ->postJson('/gestion/api/passkeys/options')->assertStatus(423);

        // Confirmation forte expirée : refus.
        $this->actingAs($admin)->withSession([RecentAuth::CONFIRMED => time() - 700, RecentAuth::STRONG => time() - 700])
            ->postJson('/gestion/api/passkeys/options')->assertStatus(423);

        // Un administrateur sans TOTP confirmé est refusé (et déconnecté).
        $noTotp = User::query()->create(['name' => 'B', 'email' => 'b@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $this->actingAs($noTotp)->withSession([RecentAuth::CONFIRMED => time(), RecentAuth::STRONG => time()])
            ->postJson('/gestion/api/passkeys/options')->assertForbidden();

        $this->assertSame(0, Passkey::query()->count());
    }

    public function test_strong_confirmation_comes_only_from_password_and_totp(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->post('/gestion/confirmer', ['password' => self::ADMIN_PASSWORD, 'code' => $this->totp()])
            ->assertRedirect('/gestion/acces');

        $this->postJson('/gestion/api/passkeys/options')->assertOk()
            ->assertJsonPath('options.authenticatorSelection.userVerification', 'required')
            ->assertJsonPath('options.authenticatorSelection.residentKey', 'required')
            ->assertJsonPath('options.attestation', 'none');
    }

    public function test_registration_stores_only_public_key_material_and_is_journaled(): void
    {
        $admin = $this->makeAdmin();
        $this->registerPasskey($admin, 'iPhone de test');

        $passkey = Passkey::query()->sole();
        $this->assertSame('iPhone de test', $passkey->name);
        $this->assertSame((string) $admin->id, (string) $passkey->user_id);
        $this->assertArrayHasKey('credentialPublicKey', $passkey->credential);

        // La liste n'expose ni la clé publique ni l'identifiant WebAuthn.
        $list = $this->getJson('/gestion/api/passkeys')->assertOk()->assertJsonPath('passkeys.0.name', 'iPhone de test');
        $this->assertStringNotContainsString($passkey->credential_id, (string) $list->getContent());
        $this->assertStringNotContainsString('credentialPublicKey', (string) $list->getContent());

        $this->assertSame(1, AuditLog::query()->where('action', 'passkey.registered')->count());
    }

    public function test_registration_rejects_a_missing_user_verification_or_foreign_origin(): void
    {
        $admin = $this->makeAdmin();
        $device = $this->authenticator();
        $this->actingAs($admin)->withSession([RecentAuth::CONFIRMED => time(), RecentAuth::STRONG => time()]);

        $options = $this->postJson('/gestion/api/passkeys/options')->json('options');
        $this->postJson('/gestion/api/passkeys', ['name' => 'X', 'credential' => $device->create($options, userVerified: false)])
            ->assertUnprocessable();

        $options = $this->postJson('/gestion/api/passkeys/options')->json('options');
        $this->postJson('/gestion/api/passkeys', ['name' => 'X', 'credential' => $device->create($options, origin: 'https://hameconnage.invalid')])
            ->assertUnprocessable();

        // Options consommées : une réponse rejouée est refusée.
        $options = $this->postJson('/gestion/api/passkeys/options')->json('options');
        $credential = $device->create($options);
        $this->postJson('/gestion/api/passkeys', ['name' => 'X', 'credential' => $credential])->assertCreated();
        $this->postJson('/gestion/api/passkeys', ['name' => 'Y', 'credential' => $credential])->assertUnprocessable();

        $this->assertSame(1, Passkey::query()->count());
    }

    public function test_passkey_alone_opens_an_admin_session(): void
    {
        $admin = $this->makeAdmin();
        $device = $this->registerPasskey($admin);
        $this->logoutLocally();

        $this->loginWithPasskey($device)->assertOk()->assertJsonPath('redirect', url('/gestion'));
        $this->assertAuthenticatedAs($admin);
        $this->get('/gestion')->assertOk();

        $login = AuditLog::query()->where('action', 'auth.login')->latest('id')->first();
        $this->assertSame('passkey', $login->context['method']);
        $this->assertNotNull(Passkey::query()->sole()->last_used_at);

        // Une connexion par clé ne vaut pas confirmation récente.
        $this->postJson('/gestion/api/card-links', ['label' => 'X'])->assertStatus(423);
    }

    public function test_passkey_login_rejects_replays_wrong_origin_wrong_domain_and_missing_verification(): void
    {
        $admin = $this->makeAdmin();
        $device = $this->registerPasskey($admin);
        $this->logoutLocally();

        $this->loginWithPasskey($device, ['userVerified' => false])->assertUnprocessable();
        $this->loginWithPasskey($device, ['origin' => 'https://hameconnage.invalid'])->assertUnprocessable();
        // Clé inscrite pour un autre domaine (ex. TEST présentée en PRODUCTION).
        $this->loginWithPasskey($device, ['rpId' => 'autre-domaine.invalid'])->assertUnprocessable();
        $this->assertGuest();

        // Réponse valide, mais défi déjà consommé : refus.
        $this->clearPasskeyLimiter();
        $options = $this->getJson('/gestion/passkeys/login/options')->json('options');
        $credential = $device->get($options);
        $this->postJson('/gestion/passkeys/login', ['credential' => $credential])->assertOk();
        $this->logoutLocally();
        $this->postJson('/gestion/passkeys/login', ['credential' => $credential])->assertUnprocessable();
        $this->assertGuest();

        $this->assertGreaterThanOrEqual(3, AuditLog::query()->where('action', 'auth.passkey_failed')->count());
    }

    public function test_challenge_expires_on_the_server_after_two_minutes(): void
    {
        $admin = $this->makeAdmin();
        $device = $this->registerPasskey($admin);
        $this->logoutLocally();

        $options = $this->getJson('/gestion/passkeys/login/options')->json('options');
        $this->travel(PasskeyCeremony::TTL_SECONDS + 1)->seconds();

        $this->postJson('/gestion/passkeys/login', ['credential' => $device->get($options)])->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_challenge_is_consumed_once_even_by_concurrent_requests(): void
    {
        $admin = $this->makeAdmin();
        $device = $this->registerPasskey($admin);
        $this->logoutLocally();

        $options = $this->getJson('/gestion/passkeys/login/options')->json('options');
        // Deux requêtes simultanées ont lu la même session avant que l'une ne la modifie.
        $stored = session('gestion.passkey.login');

        $this->postJson('/gestion/passkeys/login', ['credential' => $device->get($options)])->assertOk();
        $this->logoutLocally();

        $this->withSession(['gestion.passkey.login' => $stored])
            ->postJson('/gestion/passkeys/login', ['credential' => $device->get($options)])
            ->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_registration_challenge_is_also_single_use_across_concurrent_requests(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin)->withSession([RecentAuth::CONFIRMED => time(), RecentAuth::STRONG => time()]);
        $options = $this->postJson('/gestion/api/passkeys/options')->json('options');
        $stored = session('gestion.passkey.registration');

        $this->postJson('/gestion/api/passkeys', ['name' => 'A', 'credential' => $this->authenticator()->create($options)])->assertCreated();
        $this->withSession(['gestion.passkey.registration' => $stored])
            ->postJson('/gestion/api/passkeys', ['name' => 'B', 'credential' => $this->authenticator()->create($options)])
            ->assertUnprocessable();

        $this->assertSame(1, Passkey::query()->count());
    }

    public function test_ten_passkey_limit_is_checked_at_final_registration(): void
    {
        $admin = $this->makeAdmin();
        for ($i = 1; $i <= PasskeyController::MAX_PASSKEYS - 1; $i++) {
            $this->insertDummyPasskey($admin, "Clé {$i}");
        }

        $this->actingAs($admin)->withSession([RecentAuth::CONFIRMED => time(), RecentAuth::STRONG => time()]);
        $options = $this->postJson('/gestion/api/passkeys/options')->assertOk()->json('options');

        // Une autre inscription s'est terminée entre-temps (requête concurrente) : la 10e clé existe.
        $this->insertDummyPasskey($admin, 'Clé concurrente');

        $this->postJson('/gestion/api/passkeys', ['name' => 'Onzième', 'credential' => $this->authenticator()->create($options)])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame(PasskeyController::MAX_PASSKEYS, Passkey::query()->count());

        // Au maximum, même la demande d'options est refusée.
        $this->postJson('/gestion/api/passkeys/options')->assertUnprocessable();
    }

    private function insertDummyPasskey(User $admin, string $name): void
    {
        $admin->passkeys()->create([
            'name' => $name,
            'credential_id' => SoftAuthenticator::b64url(random_bytes(32)),
            'credential' => ['fictif' => true],
        ]);
    }

    public function test_a_test_passkey_is_refused_on_another_domain(): void
    {
        $admin = $this->makeAdmin();
        $device = $this->registerPasskey($admin);
        $this->logoutLocally();

        // L'application déployée sur un autre domaine (PRODUCTION) : même base, autre identité de service.
        config(['passkeys.relying_party_id' => 'entre-temps.invalid', 'passkeys.allowed_origins' => ['https://entre-temps.invalid']]);
        $device->origin = 'https://entre-temps.invalid';

        $this->loginWithPasskey($device)->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_passkey_login_is_refused_when_totp_is_not_configured(): void
    {
        $admin = $this->makeAdmin();
        $device = $this->registerPasskey($admin);
        $this->logoutLocally();
        $admin->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();

        $this->loginWithPasskey($device)->assertUnprocessable();
        $this->assertGuest();
        $this->assertSame(1, AuditLog::query()->where('action', 'auth.passkey_refused')->count());
    }

    public function test_unknown_passkey_is_refused(): void
    {
        $this->makeAdmin();
        $stranger = $this->authenticator();
        $options = $this->getJson('/gestion/passkeys/login/options')->json('options');

        $this->postJson('/gestion/passkeys/login', ['credential' => $stranger->get($options)])->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_passkey_login_is_throttled(): void
    {
        $this->makeAdmin();
        $this->clearPasskeyLimiter();

        for ($i = 0; $i < 30; $i++) {
            $this->getJson('/gestion/passkeys/login/options');
        }

        $this->getJson('/gestion/passkeys/login/options')->assertStatus(429);
    }

    public function test_recent_confirmation_with_passkey_allows_sensitive_actions_but_not_registration(): void
    {
        $admin = $this->makeAdmin();
        $device = $this->registerPasskey($admin);
        $this->flushSession();
        $this->actingAs($admin);

        $this->get('/gestion/confirmer?retour=securite')->assertOk()->assertSee('Confirmer avec une clé d’accès');
        $this->get('/gestion/confirmer?fort=1')->assertOk()->assertDontSee('Confirmer avec une clé d’accès');

        $options = $this->getJson('/gestion/passkeys/confirm/options')->assertOk()->json('options');
        $this->assertCount(1, $options['allowCredentials']);
        $this->postJson('/gestion/passkeys/confirm', ['credential' => $device->get($options)])
            ->assertOk()->assertJsonPath('redirect', url('/gestion/securite'));

        $this->postJson('/gestion/api/card-links', ['label' => 'X'])->assertCreated();
        $this->postJson('/gestion/api/passkeys/options')->assertStatus(423);

        $this->assertSame('passkey', AuditLog::query()->where('action', 'auth.confirmed')->latest('id')->value('context')['method']);
    }

    public function test_passkey_confirmation_unlocks_collection_hard_delete_and_returns_to_collection(): void
    {
        $admin = $this->makeAdmin();
        $device = $this->registerPasskey($admin);
        $this->flushSession();
        $this->actingAs($admin);

        $bottle = Bottle::query()->create([
            'uuid' => (string) Str::uuid7(), 'name' => 'Bouteille fictive à supprimer',
            'category_id' => Category::query()->firstOrCreate(['slug' => 'whisky'], ['name' => 'Whisky'])->id, 'status' => 'available',
        ]);
        $url = "/gestion/api/collection/bottles/{$bottle->uuid}";
        $this->deleteJson($url, ['confirm_name' => 'Bouteille fictive à supprimer'])->assertStatus(423);

        $this->get('/gestion/confirmer?retour=/gestion/collection')->assertOk()->assertSee('Confirmer avec une clé d’accès');
        $options = $this->getJson('/gestion/passkeys/confirm/options')->assertOk()->json('options');
        $this->postJson('/gestion/passkeys/confirm', ['credential' => $device->get($options)])
            ->assertOk()->assertJsonPath('redirect', url('/gestion/collection'));

        $this->deleteJson($url, ['confirm_name' => 'Bouteille fictive à supprimer'])->assertOk();
        $this->assertNull($bottle->fresh());
    }

    public function test_confirmation_refuses_a_passkey_of_another_account(): void
    {
        $admin = $this->makeAdmin();
        $other = User::query()->create(['name' => 'B', 'email' => 'b@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $other->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        // Lot 8b : seul le compte d'un hôte actif accède à la gestion ; l'autre compte est un second hôte fictif.
        config(['entretemps.hosts.second_enabled' => true]);
        $this->actingAs($admin)->getJson('/gestion/api/hotes')->assertOk();
        Host::query()->create(['user_id' => $other->id, 'is_owner' => false]);
        $foreign = $this->registerPasskey($other);
        $this->flushSession();

        $this->actingAs($admin);
        $options = $this->getJson('/gestion/passkeys/confirm/options')->json('options');
        $this->postJson('/gestion/passkeys/confirm', ['credential' => $foreign->get($options)])->assertUnprocessable();
        $this->postJson('/gestion/api/card-links', ['label' => 'X'])->assertStatus(423);
    }

    public function test_deleting_a_passkey_requires_confirmation_and_closes_other_sessions(): void
    {
        $admin = $this->makeAdmin();
        $device = $this->registerPasskey($admin);
        $passkey = Passkey::query()->sole();
        $this->flushSession();

        $this->actingAs($admin)->deleteJson("/gestion/api/passkeys/{$passkey->id}")->assertStatus(423);
        $this->assertSame(1, Passkey::query()->count());

        DB::table('sessions')->insert(['id' => 'autre-appareil', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()]);
        $remember = $admin->fresh()->getRememberToken();

        $this->actingAs($admin)->withSession([RecentAuth::CONFIRMED => time()])
            ->deleteJson("/gestion/api/passkeys/{$passkey->id}")->assertOk()->assertJsonPath('closedSessions', 1);

        $this->assertSame(0, Passkey::query()->count());
        $this->assertSame(0, DB::table('sessions')->where('id', 'autre-appareil')->count());
        $this->assertNotSame($remember, $admin->fresh()->getRememberToken());
        $this->assertAuthenticatedAs($admin);
        $this->assertSame(1, AuditLog::query()->where('action', 'passkey.deleted')->count());

        // La clé supprimée est refusée immédiatement.
        $this->logoutLocally();
        $this->loginWithPasskey($device)->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_close_other_sessions_requires_confirmation(): void
    {
        $admin = $this->makeAdmin();
        DB::table('sessions')->insert(['id' => 'tablette', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($admin)->postJson('/gestion/api/sessions/close-others')->assertStatus(423);
        $this->assertSame(1, DB::table('sessions')->where('id', 'tablette')->count());

        $this->actingAs($admin)->withSession([RecentAuth::CONFIRMED => time()])
            ->postJson('/gestion/api/sessions/close-others')->assertOk()->assertJsonPath('closedSessions', 1);
        $this->assertSame(0, DB::table('sessions')->where('id', 'tablette')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'auth.other_sessions_closed')->count());
    }

    public function test_console_revokes_every_passkey_and_session(): void
    {
        $admin = $this->makeAdmin();
        $device = $this->registerPasskey($admin);
        $this->logoutLocally();
        DB::table('sessions')->insert(['id' => 'telephone-perdu', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()]);

        $this->artisan('admin:passkeys:list')->expectsOutputToContain('iPhone')->assertSuccessful();
        $this->artisan('admin:passkeys:revoke-all')
            ->expectsConfirmation('Supprimer les 1 clé(s) d’accès de admin@test.invalid ? Toutes ses sessions seront fermées.', 'yes')
            ->assertSuccessful();

        $this->assertSame(0, Passkey::query()->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $admin->id)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'admin.passkeys_revoked')->count());
        $this->loginWithPasskey($device)->assertUnprocessable();
    }

    public function test_password_and_totp_remain_the_fallback_and_no_email_recovery_exists(): void
    {
        $admin = $this->makeAdmin();
        $this->registerPasskey($admin);
        $this->logoutLocally();

        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD])
            ->assertRedirect('/gestion/two-factor-challenge');
        $this->post('/gestion/two-factor-challenge', ['code' => $this->totp()])->assertRedirect('/gestion');
        $this->assertAuthenticatedAs($admin);
        $this->assertSame('password_totp', AuditLog::query()->where('action', 'auth.login')->latest('id')->value('context')['method']);

        // Code de secours toujours accepté.
        $this->logoutLocally();
        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $this->post('/gestion/two-factor-challenge', ['recovery_code' => 'secours-0001-aaaa'])->assertRedirect('/gestion');
        $this->assertAuthenticatedAs($admin);

        // Aucune récupération par e-mail.
        $this->logoutLocally();
        foreach (['/gestion/forgot-password', '/gestion/reset-password', '/forgot-password', '/gestion/passkeys/recover'] as $uri) {
            $this->assertContains($this->postJson($uri, ['email' => 'admin@test.invalid'])->status(), [404, 405]);
        }
    }

    public function test_login_page_offers_passkey_without_exposing_admin_data(): void
    {
        $this->makeAdmin();

        $this->get('/gestion/login')->assertOk()
            ->assertSee('Se connecter avec une clé d’accès')
            ->assertSee('/gestion.webmanifest')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->getJson('/gestion/passkeys/login/options')->assertOk()
            ->assertJsonPath('options.allowCredentials', [])
            ->assertJsonPath('options.userVerification', 'required')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
    }

    public function test_card_guests_cannot_reach_passkey_management(): void
    {
        [, $token] = $this->newLink();
        $this->openCardSession($token);

        $this->getJson('/gestion/api/passkeys')->assertUnauthorized();
        $this->postJson('/gestion/api/passkeys/options')->assertUnauthorized();
        $this->getJson('/gestion/passkeys/confirm/options')->assertUnauthorized();
    }

    public function test_installable_manifest_is_scoped_to_admin_and_has_no_service_worker(): void
    {
        $manifest = json_decode((string) file_get_contents(public_path('gestion.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('/gestion', $manifest['scope']);
        $this->assertSame('/gestion', $manifest['start_url']);
        foreach ($manifest['icons'] as $icon) {
            $this->assertFileExists(public_path(ltrim($icon['src'], '/')));
        }
        $this->assertFileDoesNotExist(public_path('sw.js'));
        $this->assertFileDoesNotExist(public_path('service-worker.js'));
        $this->assertSame('standalone', $manifest['display']);
        $this->assertContains('maskable', array_column($manifest['icons'], 'purpose'));
        $this->assertStringContainsString('AddType application/manifest+json .webmanifest', (string) file_get_contents(public_path('.htaccess')));
    }

    /** Décisions 0054 et 0057 : deux applications distinctes, chacune annoncée sur ses pages seulement. */
    public function test_admin_and_card_announce_their_own_installation(): void
    {
        $this->get('/gestion/login')->assertOk()->assertSee('/gestion.webmanifest', false)->assertDontSee('/carte.webmanifest', false)
            ->assertSee('/icons/application-180.png', false);
        $card = $this->get('/')->assertOk()->assertSee('/carte.webmanifest', false)->assertDontSee('gestion.webmanifest', false);
        $this->assertStringContainsString('apple-mobile-web-app-capable', (string) $card->getContent());
        $this->assertStringNotContainsString('serviceWorker', (string) $card->getContent());
    }

    /** Le manifeste de la carte est public : ni jeton, ni lien d'accès, ni mention de la gestion. */
    public function test_card_manifest_carries_no_access(): void
    {
        $raw = (string) file_get_contents(public_path('carte.webmanifest'));
        $manifest = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['/', '/', '/'], [$manifest['id'], $manifest['start_url'], $manifest['scope']]);
        $this->assertStringNotContainsStringIgnoringCase('acces', $raw);
        $this->assertStringNotContainsStringIgnoringCase('gestion', $raw);
        foreach ($manifest['icons'] as $icon) {
            $this->assertFileExists(public_path(ltrim($icon['src'], '/')));
        }
    }
}
