<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CardAccessLink;
use App\Services\CardAccess;
use App\Support\AdminPassword;
use App\Support\AdminSessions;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Corrections de la revue ChatGPT (PR 1, § 2) : TOTP en console, sessions, confirmation récente, journal. */
class AdminSecurityTest extends TestCase
{
    use RefreshDatabase;

    public static function fortifyTwoFactorManagementRoutes(): array
    {
        return [
            ['GET', '/gestion/user/two-factor-qr-code'],
            ['GET', '/gestion/user/two-factor-secret-key'],
            ['GET', '/gestion/user/two-factor-recovery-codes'],
            ['POST', '/gestion/user/two-factor-recovery-codes'],
            ['POST', '/gestion/user/two-factor-authentication'],
            ['POST', '/gestion/user/confirmed-two-factor-authentication'],
            ['DELETE', '/gestion/user/two-factor-authentication'],
            ['GET', '/gestion/user/confirm-password'],
            ['GET', '/gestion/user/confirmed-password-status'],
            ['PUT', '/gestion/user/password'],
        ];
    }

    #[DataProvider('fortifyTwoFactorManagementRoutes')]
    public function test_totp_management_routes_do_not_exist_on_the_web(string $method, string $uri): void
    {
        $user = $this->makeAdmin();
        $before = $user->two_factor_secret;

        $response = $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->json($method, $uri);

        $this->assertContains($response->status(), [404, 405]);
        $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', (string) $response->getContent());
        $this->assertStringNotContainsString('secours-0001', (string) $response->getContent());
        $this->assertSame($before, $user->fresh()->two_factor_secret);
    }

    public function test_sensitive_actions_require_a_recent_confirmation(): void
    {
        $admin = $this->makeAdmin();
        [$link] = $this->newLink();

        $this->actingAs($admin)->postJson('/gestion/api/card-links', ['label' => 'X'])->assertStatus(423);
        $this->actingAs($admin)->postJson("/gestion/api/card-links/{$link->uuid}/revoke")->assertStatus(423);
        $this->actingAs($admin)->postJson("/gestion/api/card-links/{$link->uuid}/renew")->assertStatus(423);
        $this->actingAs($admin)->getJson("/gestion/api/card-links/{$link->uuid}/url")->assertStatus(423);
        $this->assertTrue($link->fresh()->isActive());

        // La simple consultation de la liste reste possible.
        $this->actingAs($admin)->getJson('/gestion/api/card-links')->assertOk();
    }

    /** Décision 0055 (28.12) : QR existant sans confirmation récente, mais jamais hors session administrateur + TOTP. */
    public function test_existing_qr_is_shown_without_recent_confirmation_but_never_outside_the_admin_session(): void
    {
        [$link, $token] = $this->newLink('QR du bar');
        [$second, $secondToken] = $this->newLink('Second QR du bar');
        $uri = '/gestion/api/card-links/bar/qr.svg';

        // Anonyme, puis invité porteur d'une session de carte : refusés.
        $this->get($uri)->assertUnauthorized();
        $this->getJson($uri)->assertUnauthorized();
        $session = $this->postJson('/api/card/session', ['token' => $token])->assertSuccessful();
        $cookie = $session->getCookie(config('entretemps.card_cookie'), false)->getValue();
        $this->withUnencryptedCookie(config('entretemps.card_cookie'), $cookie)->getJson($uri)->assertUnauthorized();

        // Administrateur : affiché sans confirmation récente, jamais mis en cache.
        $admin = $this->makeAdmin();
        // Rien n'est désigné d'après un nom ; désigner demande la confirmation récente.
        $this->actingAs($admin)->get($uri)->assertNotFound();
        $this->actingAs($admin)->postJson("/gestion/api/card-links/{$link->uuid}/bar")->assertStatus(423);
        $this->withSession(['auth.password_confirmed_at' => time()])->actingAs($admin)->postJson("/gestion/api/card-links/{$link->uuid}/bar")
            ->assertOk()->assertJsonPath('link.bar', true);
        $this->withSession(['auth.password_confirmed_at' => 0]);

        // Second lien actif : jamais servi par cette route, et confirmation exigée sur la sienne.
        foreach ([$link, $second] as $l) {
            $this->actingAs($admin)->getJson("/gestion/api/card-links/{$l->uuid}/qr.svg")->assertStatus(423);
        }

        $r = $this->actingAs($admin)->get($uri)->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
        $this->assertStringNotContainsString($token, (string) $r->getContent());

        // Journal : affichage tracé, sans jeton ni adresse.
        $entry = AuditLog::query()->where('action', 'card_link.qr_displayed')->sole();
        $this->assertSame($link->uuid, $entry->target_id);
        $this->assertStringNotContainsString($token, AuditLog::query()->get()->toJson());

        $this->assertStringNotContainsString($secondToken, AuditLog::query()->get()->toJson());

        // Un seul QR du bar ; renouvelé, il le reste ; révoqué, aucun autre ne le remplace.
        $access = app(CardAccess::class);
        $this->assertTrue($access->designateBar($second));
        $this->assertSame([$second->id], CardAccessLink::query()->where('is_bar', true)->pluck('id')->all());
        [$renewed] = $access->renew($second->refresh());
        $this->assertSame([$renewed->id], CardAccessLink::query()->where('is_bar', true)->pluck('id')->all());
        $access->revoke($renewed->refresh());
        $this->assertFalse($access->designateBar($renewed->refresh()));
        $this->actingAs($admin)->get($uri)->assertNotFound();
        $this->assertTrue($access->designateBar($link));

        // Limite de fréquence propre à cette route.
        $this->assertContains('throttle:30,1,carte-qr-bar', app('router')->getRoutes()->match(request()->create($uri))->gatherMiddleware());

        // Lien révoqué : plus de QR.
        $link->forceFill(['revoked_at' => now()])->save();
        $this->actingAs($admin)->get($uri)->assertNotFound();

        // Second facteur non confirmé : refusé.
        $link->forceFill(['revoked_at' => null])->save();
        $admin->forceFill(['two_factor_confirmed_at' => null])->save();
        $this->assertNotSame(200, $this->actingAs($admin->fresh())->get($uri)->status());
    }

    public function test_full_link_url_is_revealed_only_after_recent_confirmation(): void
    {
        $admin = $this->makeAdmin();
        [$link, $token] = $this->newLink('QR du bar');

        // Métadonnées consultables sans confirmation, jamais le jeton ni l'URL complète.
        $list = $this->actingAs($admin)->getJson('/gestion/api/card-links')->assertOk();
        $list->assertJsonPath('links.0.label', 'QR du bar')->assertJsonMissingPath('links.0.url');
        $this->assertStringNotContainsString($token, (string) $list->getContent());

        $this->actingAs($admin)->getJson("/gestion/api/card-links/{$link->uuid}/url")->assertStatus(423);

        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->actingAs($admin)->getJson("/gestion/api/card-links/{$link->uuid}/url")
            ->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertJsonPath('url', rtrim((string) config('app.url'), '/').'/#acces='.$token);
        $this->assertDatabaseHas('audit_log', ['action' => 'card_link.url_revealed', 'target_id' => $link->uuid]);

        app(CardAccess::class)->revoke($link);
        $this->actingAs($admin)->getJson("/gestion/api/card-links/{$link->uuid}/url")->assertNotFound();
    }

    public function test_confirmation_requires_password_and_totp_and_expires(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->post('/gestion/confirmer', ['password' => self::ADMIN_PASSWORD, 'code' => '000000'])
            ->assertSessionHasErrors('password');
        $this->actingAs($admin)->post('/gestion/confirmer', ['password' => 'faux-mot-de-passe', 'code' => $this->totp()])
            ->assertSessionHasErrors('password');
        $this->actingAs($admin)->postJson('/gestion/api/card-links', ['label' => 'X'])->assertStatus(423);

        $this->actingAs($admin)->post('/gestion/confirmer', ['password' => self::ADMIN_PASSWORD, 'code' => $this->totp()])
            ->assertRedirect('/gestion/acces');
        $this->actingAs($admin)->postJson('/gestion/api/card-links', ['label' => 'X'])->assertCreated();

        $this->travel(11)->minutes();
        $this->actingAs($admin)->postJson('/gestion/api/card-links', ['label' => 'Y'])->assertStatus(423);
    }

    /** Décision 0091 : la page restée ouverte confirme en JSON et reçoit le jeton CSRF de la session renouvelée. */
    public function test_confirmation_in_place_answers_in_json_with_the_renewed_csrf_token(): void
    {
        $admin = $this->makeAdmin();
        $this->getJson('/gestion/confirmer')->assertUnauthorized();
        $this->actingAs($admin)->getJson('/gestion/confirmer')->assertOk()->assertExactJson(['passkey' => false]);

        $this->postJson('/gestion/confirmer', ['password' => self::ADMIN_PASSWORD, 'code' => '000000'])
            ->assertUnprocessable()->assertJsonMissingPath('csrf');
        $this->postJson('/gestion/api/card-links', ['label' => 'X'])->assertStatus(423);
        $this->assertDatabaseMissing('card_access_links', ['label' => 'X']);

        $before = session()->token();
        $r = $this->postJson('/gestion/confirmer', ['password' => self::ADMIN_PASSWORD, 'code' => $this->totp()])->assertOk();
        $this->assertSame(['csrf' => session()->token()], $r->json());
        $this->assertNotSame($before, $r->json('csrf'));
        $this->postJson('/gestion/api/card-links', ['label' => 'X'])->assertCreated();
    }

    public function test_confirmation_is_throttled(): void
    {
        $admin = $this->makeAdmin();
        RateLimiter::clear('confirm|'.$admin->id.'|127.0.0.1');

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($admin)->post('/gestion/confirmer', ['password' => 'faux', 'code' => '000000']);
        }

        $this->actingAs($admin)->post('/gestion/confirmer', ['password' => self::ADMIN_PASSWORD, 'code' => $this->totp()])
            ->assertStatus(429);
    }

    public function test_totp_challenge_is_throttled_after_five_failures(): void
    {
        $this->makeAdmin();
        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD])
            ->assertRedirect('/gestion/two-factor-challenge');

        for ($i = 0; $i < 5; $i++) {
            $this->post('/gestion/two-factor-challenge', ['code' => '000000']);
        }

        $this->post('/gestion/two-factor-challenge', ['code' => $this->totp()])->assertStatus(429);
        $this->assertGuest();
    }

    public function test_invalidation_closes_sessions_and_remember_cookie(): void
    {
        $admin = $this->makeAdmin();
        $name = 'remember_web_'.sha1(SessionGuard::class);

        // Connexion réelle avec « se souvenir de moi » : récupère le cookie persistant émis.
        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD, 'remember' => 'on']);
        $recaller = $this->post('/gestion/two-factor-challenge', ['code' => $this->totp()])->getCookie($name, false)?->getValue();
        $this->assertNotNull($recaller);

        $this->resetAuthState();
        $this->withCredentials()->withUnencryptedCookie($name, $recaller)->getJson('/gestion/api/card-links')->assertOk();

        DB::table('sessions')->insert(['id' => 'session-a', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()]);
        $this->assertGreaterThanOrEqual(1, AdminSessions::invalidateAll($admin->fresh()));

        $this->resetAuthState();
        $this->withCredentials()->withUnencryptedCookie($name, $recaller)->getJson('/gestion/api/card-links')->assertUnauthorized();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $admin->id)->count());
    }

    private function resetAuthState(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
    }

    public function test_totp_reset_from_console_invalidates_all_sessions(): void
    {
        $admin = $this->makeAdmin();
        $oldToken = $admin->getRememberToken();
        DB::table('sessions')->insert(['id' => 'session-b', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()]);

        $provider = $this->mock(TwoFactorAuthenticationProvider::class);
        $provider->shouldReceive('generateSecretKey')->andReturn('NOUVEAUSECRETNOUVEAUSECRET234567');
        $provider->shouldReceive('qrCodeUrl')->andReturn('otpauth://totp/test');
        $provider->shouldReceive('verify')->andReturn(true);

        $this->artisan('admin:reset-2fa')
            ->expectsConfirmation('Remplacer la double authentification de admin@test.invalid ? Toutes ses sessions seront fermées.', 'yes')
            ->expectsQuestion('Code à 6 chiffres affiché par l\'application', '123456')
            ->assertSuccessful();

        $this->assertSame(0, DB::table('sessions')->where('user_id', $admin->id)->count());
        $this->assertNotSame($oldToken, $admin->fresh()->getRememberToken());
        $this->assertSame('NOUVEAUSECRETNOUVEAUSECRET234567', decrypt($admin->fresh()->two_factor_secret));
        $this->assertDatabaseHas('audit_log', ['action' => 'admin.2fa_reset']);
    }

    public function test_password_recovery_from_console(): void
    {
        $admin = $this->makeAdmin();
        DB::table('sessions')->insert(['id' => 'session-c', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()]);

        $this->artisan('admin:password')
            ->expectsConfirmation('Remplacer le mot de passe de admin@test.invalid ? Toutes ses sessions seront fermées.', 'yes')
            ->expectsQuestion('Nouveau mot de passe (14 caractères minimum, lettres et chiffres)', self::recoveryPassword())
            ->expectsQuestion('Confirmez le mot de passe', self::recoveryPassword())
            ->assertSuccessful();

        $this->assertSame(0, DB::table('sessions')->where('user_id', $admin->id)->count());
        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $this->assertGuest();
        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::recoveryPassword()])
            ->assertRedirect('/gestion/two-factor-challenge');
        // Le TOTP reste exigé après la récupération du mot de passe.
        $this->assertGuest();
    }

    /** Mot de passe fictif de test (assemblé pour ne pas ressembler à un secret). */
    private static function recoveryPassword(): string
    {
        return implode('-', ['nouveau', 'mot', 'de', 'passe', '42']);
    }

    public function test_weak_recovery_password_is_refused(): void
    {
        $this->makeAdmin();

        $this->artisan('admin:password')
            ->expectsConfirmation('Remplacer le mot de passe de admin@test.invalid ? Toutes ses sessions seront fermées.', 'yes')
            ->expectsQuestion('Nouveau mot de passe (14 caractères minimum, lettres et chiffres)', 'court1')
            ->expectsQuestion('Confirmez le mot de passe', 'court1')
            ->assertFailed();
    }

    public function test_passwords_are_hashed_with_argon2id(): void
    {
        $admin = $this->makeAdmin();

        $this->assertSame('argon2id', config('hashing.driver'));
        $this->assertStringStartsWith('$argon2id$', $admin->getAuthPassword());
        $this->assertSame('argon2id', password_get_info($admin->getAuthPassword())['algoName']);
    }

    public function test_login_errors_are_translated(): void
    {
        $this->makeAdmin();

        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => 'mauvais-secret-tape'])
            ->assertSessionHasErrors(['email' => 'Identifiants incorrects.']);
        $this->assertStringNotContainsString('auth.', __('auth.throttle', ['seconds' => 60]));

        // Messages de la console de création du compte (mot de passe trop faible ou non confirmé).
        $errors = validator(
            ['email' => 'pas-une-adresse', 'password' => 'abcdefghijklmn', 'password_confirmation' => 'autre'],
            ['email' => ['email'], 'password' => AdminPassword::rules()],
        )->errors()->all();
        foreach ($errors as $message) {
            $this->assertStringNotContainsString('validation.', $message);
        }
        $this->assertGreaterThanOrEqual(3, count($errors));
    }

    public function test_logins_are_journaled_without_typed_credentials(): void
    {
        $this->makeAdmin();

        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => 'mauvais-secret-tape']);
        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $this->post('/gestion/two-factor-challenge', ['code' => '000000']);
        $this->post('/gestion/two-factor-challenge', ['code' => $this->totp()])->assertRedirect('/gestion');
        $this->post('/gestion/logout');

        $actions = AuditLog::query()->orderBy('id')->pluck('action')->all();
        foreach (['auth.password_failed', 'auth.password_ok_totp_required', 'auth.totp_failed', 'auth.login', 'auth.logout'] as $expected) {
            $this->assertContains($expected, $actions);
        }

        $dump = json_encode(AuditLog::query()->get()->toArray());
        $this->assertStringNotContainsString('mauvais-secret-tape', $dump);
        $this->assertStringNotContainsString(self::ADMIN_PASSWORD, $dump);
        $this->assertStringNotContainsString('admin@test.invalid', $dump);
        $this->assertSame('127.0.0.1', AuditLog::query()->where('action', 'auth.login')->value('ip'));
    }

    public function test_private_admin_content_is_never_cached(): void
    {
        $admin = $this->makeAdmin();

        $this->get('/gestion/login')->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->actingAs($admin)->get('/gestion')->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->actingAs($admin)->get('/gestion/acces')->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->actingAs($admin)->get('/gestion/confirmer')->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->actingAs($admin)->getJson('/gestion/api/card-links')->assertHeader('Cache-Control', 'max-age=0, no-store, private');

        [$link] = $this->newLink();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->get("/gestion/api/card-links/{$link->uuid}/qr.svg")
            ->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private');
    }
}
