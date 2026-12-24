<?php

namespace Tests\Feature;

use App\Models\Media;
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

    public function test_demo_seeder_is_idempotent(): void
    {
        $this->seed(DemoSeeder::class);
        $count = DB::table('bottles')->count();
        $this->assertGreaterThan(0, $count);

        $this->seed(DemoSeeder::class);
        $this->assertSame($count, DB::table('bottles')->count());
    }

    /** Décision 0015 : relancé, le jeu de démonstration met à jour ses seules photos (détourées), sans rien dupliquer. */
    public function test_demo_seeder_refreshes_demo_photos_only(): void
    {
        $this->seed(DemoSeeder::class);
        $this->assertTrue(Media::query()->where('is_demo', true)->get()->every('has_alpha'));
        DB::table('media')->where('is_demo', true)->update(['sha256' => str_repeat('0', 64), 'has_alpha' => false]);
        $media = DB::table('media')->count();

        $this->seed(DemoSeeder::class);
        $this->assertSame($media, DB::table('media')->count());
        $this->assertSame(0, DB::table('media')->where('sha256', str_repeat('0', 64))->count());
        $this->assertTrue(Media::query()->where('is_demo', true)->get()->every('has_alpha'));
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

    public function test_security_journal_is_kept_90_days_by_default_then_purged(): void
    {
        $this->assertSame(90, config('entretemps.audit_retention_days'));
        foreach (['ancienne' => 91, 'limite' => 89, 'recente' => 1] as $action => $days) {
            DB::table('audit_log')->insert(['action' => $action, 'created_at' => now()->subDays($days)]);
        }

        $this->artisan('audit:prune')->assertSuccessful();
        $this->assertSame(['limite', 'recente'], DB::table('audit_log')->orderBy('action')->pluck('action')->all());

        config(['entretemps.audit_retention_days' => 30]);
        DB::table('audit_log')->insert(['action' => 'mois', 'created_at' => now()->subDays(45)]);
        $this->artisan('audit:prune')->assertSuccessful();
        // Avec 30 jours : « limite » (89 j) et « mois » (45 j) disparaissent aussi.
        $this->assertSame(['recente'], DB::table('audit_log')->orderBy('action')->pluck('action')->all());
    }

    public function test_webcron_triggers_the_daily_purge_at_most_once_a_day(): void
    {
        config(['entretemps.cron_probe.user' => 'webcron', 'entretemps.cron_probe.password' => str_repeat('s', 32)]);
        $auth = ['Authorization' => 'Basic '.base64_encode('webcron:'.str_repeat('s', 32))];
        DB::table('audit_log')->insert(['action' => 'ancienne', 'created_at' => now()->subDays(200)]);

        $this->get('/internal/cron', $auth)->assertOk();
        $this->assertSame(0, DB::table('audit_log')->where('action', 'ancienne')->count());

        DB::table('audit_log')->insert(['action' => 'ancienne', 'created_at' => now()->subDays(200)]);
        $this->get('/internal/cron', $auth)->assertOk();
        $this->assertSame(1, DB::table('audit_log')->where('action', 'ancienne')->count(), 'une seule purge par 24 h');

        $this->travel(25)->hours();
        $this->get('/internal/cron', $auth)->assertOk();
        $this->assertSame(0, DB::table('audit_log')->where('action', 'ancienne')->count());
    }
}
