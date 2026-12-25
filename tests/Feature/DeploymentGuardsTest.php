<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

/** Revue ChatGPT (PR 1, § 3) : garde-fous de déploiement, sauvegarde, contrôle de fonctionnement. */
class DeploymentGuardsTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        // La vérification exige que le code se trouve sous <chemin>/releases/ : on simule ce parent.
        $this->base = sys_get_temp_dir().'/et-deploy-'.bin2hex(random_bytes(4));
        mkdir($this->base.'/releases', 0700, true);
        symlink(base_path(), $this->base.'/releases/20261220000000');
        $this->app->setBasePath($this->base.'/releases/20261220000000');
    }

    protected function tearDown(): void
    {
        @unlink($this->base.'/releases/20261220000000');
        @rmdir($this->base.'/releases');
        @rmdir($this->base);
        parent::tearDown();
    }

    private function checkOptions(array $override = []): array
    {
        return array_merge([
            '--env' => 'testing',
            '--url' => config('app.url'),
            '--database' => DB::selectOne('select database() as db')->db,
            '--path' => $this->base,
        ], $override);
    }

    public function test_deploy_check_accepts_the_expected_environment(): void
    {
        $this->artisan('app:deploy-check', $this->checkOptions())->assertSuccessful();
    }

    public function test_deploy_check_refuses_any_divergence(): void
    {
        $this->artisan('app:deploy-check', $this->checkOptions(['--env' => 'test']))->assertFailed();
        $this->artisan('app:deploy-check', $this->checkOptions(['--url' => 'https://test.autre.invalid']))->assertFailed();
        $this->artisan('app:deploy-check', $this->checkOptions(['--database' => 'entretemps_production']))->assertFailed();
        $this->artisan('app:deploy-check', $this->checkOptions(['--path' => sys_get_temp_dir()]))->assertFailed();
        $this->artisan('app:deploy-check', ['--env' => 'testing'])->assertFailed();
    }

    public function test_deploy_check_refuses_a_missing_or_invalid_app_key(): void
    {
        config(['app.key' => '']);
        $this->artisan('app:deploy-check', $this->checkOptions())->assertFailed();

        config(['app.key' => 'base64:'.base64_encode('trop-court')]);
        $this->artisan('app:deploy-check', $this->checkOptions())->assertFailed();
    }

    public function test_deploy_check_refuses_debug_mode_on_test(): void
    {
        $this->app['env'] = 'test';
        config(['app.debug' => true]);

        $this->artisan('app:deploy-check', $this->checkOptions(['--env' => 'test']))->assertFailed();
    }

    public function test_deploy_check_enforces_test_and_production_isolation(): void
    {
        $this->app['env'] = 'test';
        $url = 'https://test27.entretemps.ch';
        $safe = [
            'app.debug' => false,
            'app.url' => $url,
            'session.domain' => null,
            'session.secure' => true,
            'fortify.passkeys.relying_party_id' => 'test27.entretemps.ch',
        ];
        config($safe);
        $this->artisan('app:deploy-check', $this->checkOptions(['--env' => 'test', '--url' => $url]))->assertSuccessful();
        config(array_merge($safe, ['entretemps.guest.notebook' => true, 'mail.default' => 'smtp']));
        $this->artisan('app:deploy-check', $this->checkOptions(['--env' => 'test', '--url' => $url]))->assertSuccessful();

        foreach ([
            ['session.domain' => '.entretemps.ch'],
            ['session.secure' => false],
            ['fortify.passkeys.relying_party_id' => 'entretemps.ch'],
            // Mon carnet activé sans envoi réel : le lien personnel serait écrit en clair.
            ['entretemps.guest.notebook' => true, 'mail.default' => 'log'],
            ['entretemps.guest.notebook' => true, 'mail.default' => 'array'],
        ] as $unsafe) {
            config(array_merge($safe, $unsafe));
            $this->artisan('app:deploy-check', $this->checkOptions(['--env' => 'test', '--url' => $url]))->assertFailed();
        }

        config(array_merge($safe, ['app.url' => 'http://test27.entretemps.ch']));
        $this->artisan('app:deploy-check', $this->checkOptions(['--env' => 'test', '--url' => 'http://test27.entretemps.ch']))->assertFailed();
    }

    public function test_deploy_scripts_accept_only_the_exact_test_url(): void
    {
        $check = function (string $url, string $database = 'entretemps_test', string $path = '/srv/test27'): int {
            $script = 'source '.escapeshellarg(base_path('deploy/lib-test.sh')).' && check_local_target';
            $env = 'DEPLOY_HOST=h DEPLOY_PATH='.escapeshellarg($path).' EXPECT_APP_URL='.escapeshellarg($url)
                .' EXPECT_DB_DATABASE='.escapeshellarg($database);
            exec("env -i PATH=/usr/bin:/bin {$env} bash -c ".escapeshellarg($script).' 2>/dev/null', $out, $code);

            return $code;
        };

        $this->assertSame(0, $check('https://test27.entretemps.ch'));
        foreach (['https://entretemps.ch', 'https://www.entretemps.ch', 'https://entretemps.ch/', 'http://test27.entretemps.ch',
            'https://test.entretemps.ch', 'https://test27.entretemps.ch.evil.invalid', 'https://test27.entretemps.ch/'] as $url) {
            $this->assertNotSame(0, $check($url), $url);
        }
        $this->assertNotSame(0, $check('https://test27.entretemps.ch', 'entretemps_prod'));
        $this->assertNotSame(0, $check('https://test27.entretemps.ch', 'entretemps_test', 'relatif'));
        $this->assertNotSame(0, $check('https://test27.entretemps.ch', 'entretemps_test', '/srv/test27/../prod'));
    }

    public function test_backup_is_private_verified_and_fingerprinted(): void
    {
        if ((new ExecutableFinder)->find('mariadb-dump') === null && (new ExecutableFinder)->find('mysqldump') === null) {
            $this->markTestSkipped('mariadb-dump absent.');
        }

        // La sauvegarde lit une transaction distincte : une table propre aux tests suffit.
        $file = $this->base.'/backups/test.sql.gz';
        $this->artisan('app:backup-db', ['output' => $file])->assertSuccessful();

        $this->assertSame('700', substr(sprintf('%o', fileperms(dirname($file))), -3));
        $this->assertSame('600', substr(sprintf('%o', fileperms($file)), -3));
        $this->assertStringContainsString(hash_file('sha256', $file), (string) file_get_contents($file.'.sha256'));
        $this->assertStringContainsString('Dump completed', (string) shell_exec('gzip -dc '.escapeshellarg($file).' | tail -n 1'));
        $this->assertSame([], glob(sys_get_temp_dir().'/et-db-*') ?: [], 'fichier d\'identifiants temporaire supprimé');

        // Jamais d'écrasement d'une sauvegarde existante.
        $this->artisan('app:backup-db', ['output' => $file])->assertFailed();

        array_map('unlink', glob($this->base.'/backups/*'));
        rmdir($this->base.'/backups');
    }

    public function test_backup_fails_loudly_when_the_database_is_unreachable(): void
    {
        $password = config('database.connections.mariadb.password');
        config(['database.connections.mariadb.password' => 'mauvais-mot-de-passe']);

        $file = $this->base.'/backups/echec.sql.gz';
        try {
            $this->artisan('app:backup-db', ['output' => $file])->assertFailed();
        } finally {
            config(['database.connections.mariadb.password' => $password]);
        }
        $this->assertFileDoesNotExist($file);
        @rmdir($this->base.'/backups');
    }

    public function test_smoke_check_passes_on_the_current_schema(): void
    {
        $this->artisan('app:smoke')->assertSuccessful();
    }

    public function test_restore_trial_reproduces_the_backup_in_a_separate_database(): void
    {
        $trial = 'entretemps_restauration';
        try {
            DB::statement("drop table if exists {$trial}.__acces");
        } catch (\Throwable) {
            $this->markTestSkipped("Base d'essai {$trial} non accessible.");
        }
        if ((new ExecutableFinder)->find('mariadb-dump') === null && (new ExecutableFinder)->find('mysqldump') === null) {
            $this->markTestSkipped('mariadb-dump absent.');
        }

        $file = $this->base.'/backups/essai.sql.gz';
        $this->artisan('app:backup-db', ['output' => $file])->assertSuccessful();
        $this->artisan('app:restore-db', ['file' => $file, '--into' => $trial, '--compare' => true])->assertSuccessful();

        $current = DB::selectOne('select database() as db')->db;
        $this->assertSame(
            DB::table("{$current}.migrations")->orderBy('id')->pluck('migration')->all(),
            DB::table("{$trial}.migrations")->orderBy('id')->pluck('migration')->all(),
        );

        // Empreinte falsifiée : refus avant toute écriture.
        file_put_contents($file.'.sha256', str_repeat('0', 64).'  essai.sql.gz'."\n");
        $this->artisan('app:restore-db', ['file' => $file, '--into' => $trial])->assertFailed();
        // Jamais la base courante comme « base d'essai », ni sans cible explicite.
        $this->artisan('app:restore-db', ['file' => $file, '--into' => $current])->assertFailed();
        $this->artisan('app:restore-db', ['file' => $file])->assertFailed();

        array_map('unlink', glob($this->base.'/backups/*'));
        rmdir($this->base.'/backups');
    }
}
