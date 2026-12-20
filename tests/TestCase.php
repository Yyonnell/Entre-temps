<?php

namespace Tests;

use App\Models\CardAccessLink;
use App\Models\User;
use App\Services\CardAccess;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use PragmaRX\Google2FA\Google2FA;

abstract class TestCase extends BaseTestCase
{
    protected const ADMIN_PASSWORD = 'mot-de-passe-de-test-123';

    protected function makeAdmin(bool $twoFactor = true, string $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'): User
    {
        $user = User::query()->create(['name' => 'Admin', 'email' => 'admin@test.invalid', 'password' => self::ADMIN_PASSWORD]);

        if ($twoFactor) {
            $user->forceFill([
                'two_factor_secret' => encrypt($secret),
                'two_factor_recovery_codes' => encrypt(json_encode(['secours-0001-aaaa', 'secours-0002-bbbb'])),
                'two_factor_confirmed_at' => now(),
            ])->save();
        }

        return $user;
    }

    protected function totp(string $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'): string
    {
        return (new Google2FA)->getCurrentOtp($secret);
    }

    /** Ouvre une session de carte et retourne la valeur du cookie. */
    protected function openCardSession(string $token): string
    {
        $response = $this->postJson('/api/card/session', ['token' => $token])->assertOk();
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === config('entretemps.card_cookie'));
        $this->assertNotNull($cookie);

        return (string) $cookie->getValue();
    }

    /** @return array{0: CardAccessLink, 1: string} */
    protected function newLink(string $label = 'Test'): array
    {
        return app(CardAccess::class)->createLink($label);
    }
}
