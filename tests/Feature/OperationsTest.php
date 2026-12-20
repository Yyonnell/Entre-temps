<?php

namespace Tests\Feature;

use Database\Seeders\DemoSeeder;
use Database\Seeders\E2eSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/** T8, T16, T18 : journaux sans jeton, garde-fous de démonstration, prototype WebCron. */
class OperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seeder_is_refused_in_production(): void
    {
        $this->app['env'] = 'production';
        $this->expectException(RuntimeException::class);
        app(DemoSeeder::class)->run();
    }

    public function test_e2e_seeder_is_refused_on_the_test_server_and_in_production(): void
    {
        foreach (['test', 'production'] as $env) {
            $this->app['env'] = $env;
            try {
                app(E2eSeeder::class)->run();
                $this->fail("E2eSeeder accepté en {$env}");
            } catch (RuntimeException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_assert_no_demo_command(): void
    {
        $this->artisan('app:assert-no-demo')->assertSuccessful();
        $this->seed(DemoSeeder::class);
        $this->artisan('app:assert-no-demo')->assertFailed();
    }

    public function test_token_never_appears_in_logs(): void
    {
        $log = storage_path('logs/test-token.log');
        @unlink($log);
        config(['logging.channels.single.path' => $log, 'logging.default' => 'single']);

        [, $token] = $this->newLink();
        $this->openCardSession($token);
        $this->postJson('/api/card/session', ['token' => strrev($token)])->assertUnauthorized();

        $content = is_file($log) ? (string) file_get_contents($log) : '';
        $this->assertStringNotContainsString($token, $content);
        $this->assertStringNotContainsString(strrev($token), $content);
        $this->assertDatabaseMissing('card_access_links', ['token_hash' => $token]);
    }

    public function test_cron_probe_is_hidden_when_not_configured(): void
    {
        $this->get('/internal/cron')->assertNotFound();
    }

    public function test_cron_probe_requires_valid_basic_auth(): void
    {
        config(['entretemps.cron_probe.user' => 'webcron', 'entretemps.cron_probe.password' => str_repeat('s', 32)]);

        $this->get('/internal/cron')->assertNotFound();
        $this->get('/internal/cron', ['Authorization' => 'Basic '.base64_encode('webcron:faux')])->assertNotFound();

        $this->get('/internal/cron', ['Authorization' => 'Basic '.base64_encode('webcron:'.str_repeat('s', 32))])
            ->assertOk()
            ->assertCookieMissing(config('session.cookie'));

        $this->assertSame(1, DB::table('cron_probe_runs')->count());
    }
}
