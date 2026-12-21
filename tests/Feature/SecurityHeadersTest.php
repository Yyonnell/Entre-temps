<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Tests\TestCase;

/** T14, T15 : en-têtes de sécurité, absence de cache et CSRF. */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_headers_are_present(): void
    {
        $response = $this->get('/');

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_no_page_is_indexed_by_search_engines(): void
    {
        foreach (['/', '/gestion/connexion'] as $path) {
            $this->assertStringContainsString('noindex', (string) $this->get($path)->headers->get('X-Robots-Tag'), $path);
        }
        $robots = (string) file_get_contents(public_path('robots.txt'));
        $this->assertMatchesRegularExpression('/^User-agent: \*$/m', $robots);
        $this->assertMatchesRegularExpression('/^Disallow: \/$/m', $robots);
    }

    public function test_card_api_is_never_cached(): void
    {
        $this->getJson('/api/card/bottles')->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->postJson('/api/card/session', ['token' => 'x'])->assertHeader('Cache-Control', 'max-age=0, no-store, private');
    }

    public function test_post_without_csrf_token_is_refused(): void
    {
        // Les tests désactivent CSRF par défaut uniquement en console ; on le réactive explicitement.
        $this->app['env'] = 'local';
        $this->withMiddleware()
            ->post('/api/card/session', ['token' => str_repeat('a', 43)], ['Accept' => 'application/json'])
            ->assertStatus(419);

        $this->post('/gestion/login', ['email' => 'a@b.c', 'password' => 'x'])->assertStatus(419);
        $this->assertTrue(class_exists(StartSession::class));
    }

    public function test_private_disk_is_not_exposed(): void
    {
        $this->get('/storage/media/x.webp')->assertNotFound();
    }
}
