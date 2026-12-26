<?php

namespace Tests\Feature;

use App\Backup\RestoreDrill;
use App\Models\Bottle;
use App\Models\Media;
use App\Support\RecentAuth;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Décision 0031 : essai complet de restauration à blanc, sans toucher à la base courante. */
class RestoreDrillTest extends TestCase
{
    use RefreshDatabase;

    private const TRIAL = 'entretemps_restauration';

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/et-drill-'.bin2hex(random_bytes(4));
        mkdir($this->tmp.'/storage/app/private', 0700, true);
        mkdir($this->tmp.'/travail', 0700, true);
        $this->app->useStoragePath($this->tmp.'/storage');
        Config::set('filesystems.disks.local.root', $this->tmp.'/storage/app/private');
        Storage::forgetDisk('local');
        $this->seed(DemoSeeder::class);
        Config::set('database.connections.probe', ['database' => self::TRIAL] + (array) config('database.connections.'.DB::getDefaultConnection()));
        try {
            DB::connection('probe')->getPdo();
        } catch (\Throwable) {
            $this->markTestSkipped('Base d’essai '.self::TRIAL.' non accessible.');
        }
        DB::connection('probe')->statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (DB::connection('probe')->select('show tables') as $t) {
            DB::connection('probe')->statement('DROP TABLE `'.array_values((array) $t)[0].'`');
        }
        DB::purge('probe');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    private function counts(): array
    {
        return ['bottles' => Bottle::query()->count(), 'media' => Media::query()->count()];
    }

    public function test_full_drill_restores_an_identical_copy_and_leaves_nothing_behind(): void
    {
        $before = $this->counts();
        $this->artisan('app:restore-drill', ['--into' => self::TRIAL, '--work-dir' => $this->tmp.'/travail'])
            ->expectsOutputToContain('Essai réussi')->assertSuccessful();

        $this->assertSame($before, $this->counts());
        $this->assertSame([], glob($this->tmp.'/travail/*'));
        $last = RestoreDrill::last();
        $this->assertTrue($last['ok']);
        $this->assertTrue($last['complete']);
        $this->assertSame([], $last['differences']);
        $this->assertGreaterThan(0, $last['files']);
        $this->assertSame(Bottle::query()->count(), collect($last['tables'])->firstWhere('table', 'bottles')['rows']);
        // Compte rendu : ni mot de passe, ni nom de bouteille.
        $raw = File::get(RestoreDrill::reportPath());
        $this->assertStringNotContainsString('password', $raw);
        $this->assertStringNotContainsString((string) Bottle::query()->value('name'), $raw);
        $this->assertSame('0600', substr(sprintf('%o', fileperms(RestoreDrill::reportPath())), -4));
        $this->assertDatabaseHas('audit_log', ['action' => 'backup.restore_drill']);

        // Un second essai refuse d'écraser l'essai précédent sans --reset, puis le remplace.
        $this->artisan('app:restore-drill', ['--into' => self::TRIAL, '--work-dir' => $this->tmp.'/travail'])->assertFailed();
        $this->assertStringContainsString('--reset', RestoreDrill::last()['error']);
        $this->artisan('app:restore-drill', ['--into' => self::TRIAL, '--work-dir' => $this->tmp.'/travail', '--reset' => true])->assertSuccessful();
        $this->artisan('app:restore-drill', ['--status' => true])->expectsOutputToContain('Réussi')->assertSuccessful();

        // Plus › Sauvegarde affiche le dernier essai, résumé (sans le détail des tables).
        $this->actingAs($this->makeAdmin())->withSession([RecentAuth::CONFIRMED => now()->getTimestamp()])
            ->getJson('/gestion/api/restaurations/derniere')->assertOk()
            ->assertJsonPath('drill.ok', true)->assertJsonPath('drill.error', null)
            ->assertJsonPath('drill.tables', count(RestoreDrill::last()['tables']))
            ->assertJsonMissingPath('drill.differences');
    }

    public function test_drill_refuses_the_current_database_and_unmarked_names(): void
    {
        $current = (string) config('database.connections.'.DB::getDefaultConnection().'.database');
        foreach ([$current, 'entretemps', 'autre-base_essai', ''] as $name) {
            $this->artisan('app:restore-drill', ['--into' => $name, '--work-dir' => $this->tmp.'/travail'])->assertFailed();
        }
        // Dossier de travail dans le stockage de l'application : refusé.
        $this->artisan('app:restore-drill', ['--into' => self::TRIAL, '--work-dir' => $this->tmp.'/storage'])->assertFailed();
        $this->assertNull(RestoreDrill::last());
    }

    public function test_a_missing_photo_makes_the_drill_fail_and_is_reported(): void
    {
        $media = Media::query()->whereNotNull('path')->firstOrFail();
        Storage::disk('local')->delete($media->path);
        $this->artisan('app:restore-drill', ['--into' => self::TRIAL, '--work-dir' => $this->tmp.'/travail'])->assertFailed();
        $last = RestoreDrill::last();
        $this->assertFalse($last['ok']);
        $this->assertStringContainsString('absente', $last['error']);
        $this->assertSame([], glob($this->tmp.'/travail/*'));
        $this->artisan('app:restore-drill', ['--status' => true])->expectsOutputToContain('Échec')->assertFailed();
    }

    public function test_a_connection_url_or_split_connections_are_refused_before_any_write(): void
    {
        $default = DB::getDefaultConnection();
        $c = (array) config('database.connections.'.$default);
        $before = $this->counts();
        // DB_URL désignant la base courante : elle pourrait l'emporter sur le nom demandé.
        Config::set("database.connections.{$default}.url", sprintf('mysql://%s:%s@%s:%s/%s', $c['username'], $c['password'], $c['host'], $c['port'], $c['database']));
        $this->artisan('app:restore-drill', ['--into' => self::TRIAL, '--work-dir' => $this->tmp.'/travail', '--reset' => true])->assertFailed();
        Config::set("database.connections.{$default}.url", null);
        Config::set("database.connections.{$default}.write", ['host' => [$c['host']]]);
        $this->artisan('app:restore-drill', ['--into' => self::TRIAL, '--work-dir' => $this->tmp.'/travail', '--reset' => true])->assertFailed();

        $this->assertSame($before, $this->counts());
        $this->assertNull(RestoreDrill::last());
        $this->assertSame([], glob($this->tmp.'/travail/*'));
        // Rien n'a été migré dans la base d'essai.
        Config::set('database.connections.probe', ['database' => self::TRIAL] + $c);
        $this->assertSame([], DB::connection('probe')->select('show tables'));
    }

    public function test_the_report_never_keeps_a_raw_sql_error(): void
    {
        $method = new \ReflectionMethod(RestoreDrill::class, 'diagnostic');
        $sql = new QueryException('mariadb', 'select * from bottles where name = ?', ['Secret Malt'], new \PDOException('SQLSTATE[42S02]: table absente'));
        $text = $method->invoke(null, $sql);
        $this->assertStringNotContainsString('Secret Malt', $text);
        $this->assertStringNotContainsString('select', $text);
        $this->assertStringContainsString('journal du serveur', $text);
        $this->assertSame('Dossier introuvable.', $method->invoke(null, new \RuntimeException('Dossier introuvable.')));
    }
}
