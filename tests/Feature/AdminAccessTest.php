<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T1, T2, T3 : administration protégée par mot de passe et TOTP obligatoire. */
class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public static function adminRoutes(): array
    {
        return [
            ['GET', '/gestion'],
            ['GET', '/gestion/acces'],
            ['GET', '/gestion/api/card-links'],
            ['POST', '/gestion/api/card-links'],
        ];
    }

    #[DataProvider('adminRoutes')]
    public function test_admin_routes_require_authentication(string $method, string $uri): void
    {
        $this->json($method, $uri)->assertUnauthorized();
        if ($method === 'GET' && ! str_contains($uri, '/api/')) {
            $this->get($uri)->assertRedirect('/gestion/login');
        }
    }

    public function test_password_alone_does_not_grant_access(): void
    {
        $this->makeAdmin();

        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD])
            ->assertRedirect('/gestion/two-factor-challenge');

        $this->assertGuest();
        $this->getJson('/gestion/api/card-links')->assertUnauthorized();
    }

    public function test_full_login_with_totp_grants_access(): void
    {
        $this->makeAdmin();

        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $this->post('/gestion/two-factor-challenge', ['code' => $this->totp()])->assertRedirect('/gestion');

        $this->assertAuthenticated();
        $this->getJson('/gestion/api/card-links')->assertOk();
    }

    public function test_wrong_totp_is_refused(): void
    {
        $this->makeAdmin();

        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $this->post('/gestion/two-factor-challenge', ['code' => '000000']);

        $this->assertGuest();
    }

    public function test_replayed_totp_code_is_refused(): void
    {
        $this->makeAdmin();
        $code = $this->totp();

        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $this->post('/gestion/two-factor-challenge', ['code' => $code])->assertRedirect('/gestion');
        $this->post('/gestion/logout');
        $this->assertGuest();

        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $this->post('/gestion/two-factor-challenge', ['code' => $code]);

        $this->assertGuest();
    }

    public function test_recovery_code_works_only_once(): void
    {
        $this->makeAdmin();

        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $this->post('/gestion/two-factor-challenge', ['recovery_code' => 'secours-0001-aaaa'])->assertRedirect('/gestion');
        $this->post('/gestion/logout');

        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $this->post('/gestion/two-factor-challenge', ['recovery_code' => 'secours-0001-aaaa']);
        $this->assertGuest();
    }

    public function test_login_is_throttled_after_five_failures(): void
    {
        $this->makeAdmin();
        RateLimiter::clear('admin@test.invalid|127.0.0.1');

        for ($i = 0; $i < 5; $i++) {
            $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => 'faux']);
        }

        $this->post('/gestion/login', ['email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD])
            ->assertStatus(429);
    }

    public function test_admin_without_confirmed_totp_is_logged_out(): void
    {
        $user = $this->makeAdmin(twoFactor: false);

        $this->actingAs($user)->getJson('/gestion/api/card-links')->assertForbidden();
        $this->assertGuest();
    }

    public function test_totp_cannot_be_disabled_from_the_web(): void
    {
        $user = $this->makeAdmin();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->deleteJson('/gestion/user/two-factor-authentication')
            ->assertStatus(404);

        $this->assertTrue($user->fresh()->hasConfirmedTwoFactor());
    }

    public function test_there_is_no_public_registration(): void
    {
        $this->get('/gestion/register')->assertNotFound();
        $this->get('/register')->assertNotFound();
        $this->get('/gestion/forgot-password')->assertNotFound();
        $this->assertSame(0, User::query()->count());
    }
}
