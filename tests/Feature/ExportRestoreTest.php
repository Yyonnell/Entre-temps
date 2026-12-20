<?php

namespace Tests\Feature;

use App\Backup\Exporter;
use App\Backup\ExportFormat;
use App\Backup\Restorer;
use App\Backup\TableDump;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\CardAccess;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/** Sous-lot 1b-D : export complet chiffré et restauration contrôlée (R12). */
class ExportRestoreTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'phrase-de-passe-export-42';

    private const TRIAL = 'entretemps_restauration';

    private string $tmp;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/et-export-'.bin2hex(random_bytes(4));
        mkdir($this->tmp.'/app/private', 0700, true);
        mkdir($this->tmp.'/restaure', 0700, true);
        $this->app->useStoragePath($this->tmp);
        Config::set('filesystems.disks.local.root', $this->tmp.'/app/private');
        Storage::forgetDisk('local');

        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();

        // Lot d'import avec son dossier : le chemin absolu doit suivre l'hébergement.
        $dir = $this->tmp.'/app/private/imports/lot-essai';
        mkdir($dir.'/media', 0700, true);
        file_put_contents($dir.'/manifest.json', '{"essai": true}');
        file_put_contents($dir.'/media/photo.jpg', random_bytes(256));
        DB::table('import_batches')->insert([
            'uuid' => '01a2b3c4-0000-7000-8000-000000000001', 'package_id' => '01a2b3c4-0000-7000-8000-000000000002',
            'package_kind' => 'catalogue', 'format_version' => '1.2.0', 'title' => 'Lot d’essai', 'storage_path' => $dir,
            'status' => 'ready_for_review', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    private function export(): string
    {
        return (new Exporter)->create(self::PASSWORD, $this->tmp.'/exports')['path'];
    }

    /** Base d'essai distincte, migrée à neuf (comme une installation TEST vierge). */
    private function trial(): Connection
    {
        Config::set('database.connections.restauration', ['database' => self::TRIAL] + (array) config('database.connections.'.DB::getDefaultConnection()));
        DB::purge('restauration');
        try {
            DB::connection('restauration')->getPdo();
        } catch (\Throwable) {
            $this->markTestSkipped('Base d’essai '.self::TRIAL.' non accessible.');
        }
        Artisan::call('migrate:fresh', ['--database' => 'restauration', '--force' => true]);

        return DB::connection('restauration');
    }

    private function restorer(Connection $db): Restorer
    {
        return new Restorer($db, $this->tmp.'/restaure');
    }

    public function test_export_then_restore_into_an_empty_database_gives_identical_tables_and_files(): void
    {
        $path = $this->export();
        $this->assertSame(0600, fileperms($path) & 0777);
        $this->assertFileExists($path.'.sha256');

        $db = $this->trial();
        $report = $this->restorer($db)->restore($path, self::PASSWORD);

        $source = new TableDump(DB::connection(), $this->tmp.'/app/private');
        $this->assertSame($source->exportedTables(), array_column($report['tables'], 'table'));
        foreach ($report['tables'] as $t) {
            $this->assertTrue($t['ok'], $t['table']);
            $this->assertSame(DB::table($t['table'])->count(), $db->table($t['table'])->count(), $t['table']);
        }
        $this->assertGreaterThan(0, $db->table('bottles')->count());

        // Fichiers : mêmes octets ; chemin du lot d'import réécrit pour le nouvel emplacement.
        $media = DB::table('media')->pluck('path');
        $this->assertNotEmpty($media);
        foreach ($media as $p) {
            $this->assertSame(hash_file('sha256', $this->tmp.'/app/private/'.$p), hash_file('sha256', $this->tmp.'/restaure/'.$p));
        }
        $this->assertSame($this->tmp.'/restaure/imports/lot-essai', $db->table('import_batches')->value('storage_path'));
        $this->assertFileEquals($this->tmp.'/app/private/imports/lot-essai/media/photo.jpg', $this->tmp.'/restaure/imports/lot-essai/media/photo.jpg');
        $this->assertSame(count($media->unique()) + 2, $report['files']);
    }

    public function test_archive_is_encrypted_and_never_contains_secrets_sessions_or_guest_links(): void
    {
        [, $token] = app(CardAccess::class)->createLink('Invités');
        DB::table('bottles')->where('name', 'Glen d’Or 18 ans')->update(['brand' => '=HYPERLINK("http://exemple.invalid")']);
        $path = $this->export();

        $zip = new ZipArchive;
        $zip->open($path);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $names[] = $stat['name'];
            if ($stat['name'] !== 'LISEZMOI.txt') {
                $this->assertSame(ZipArchive::EM_AES_256, $stat['encryption_method'], $stat['name']);
            }
        }
        // Sans mot de passe : rien de lisible, sauf le mode d'emploi.
        $this->assertFalse($zip->getFromName('base/bottles.json'));
        $this->assertStringContainsString('restore-export', (string) $zip->getFromName('LISEZMOI.txt'));

        foreach (array_keys(ExportFormat::EXCLUDED) as $table) {
            $this->assertNotContains("base/{$table}.json", $names);
        }
        $this->assertContains('tableur/collection.csv', $names);
        $this->assertContains('manifeste.json', $names);

        $zip->setPassword(self::PASSWORD);
        $all = '';
        foreach ($names as $name) {
            if (str_starts_with($name, 'base/') || str_starts_with($name, 'tableur/') || $name === 'manifeste.json') {
                $all .= $zip->getFromName($name);
            }
        }
        $zip->close();
        $user = DB::table('users')->first();
        $this->assertStringNotContainsString((string) $user->password, $all);
        $this->assertStringNotContainsString((string) $user->two_factor_secret, $all);
        $this->assertStringNotContainsString('secours-0001', $all);
        $this->assertStringNotContainsString($token, $all);
        $this->assertStringNotContainsString(hash('sha256', $token), $all);
        // Le tableur est lisible et neutralise les formules.
        $this->assertStringContainsString('Glen d’Or 18 ans', $all);
        $this->assertStringContainsString("\"'=HYPERLINK(", $all);
    }

    public function test_every_table_is_either_exported_or_explicitly_excluded(): void
    {
        $dump = new TableDump(DB::connection(), $this->tmp.'/app/private');
        foreach ($dump->tables() as $table) {
            $this->assertTrue(
                in_array($table, $dump->exportedTables(), true) xor array_key_exists($table, ExportFormat::EXCLUDED),
                "Table {$table} à classer : exportée ou exclue avec sa raison (ExportFormat::EXCLUDED).",
            );
        }
        foreach (['bottles', 'media', 'owner_ratings', 'owner_bottle_notes', 'acquisitions', 'sources', 'field_provenance', 'import_batches', 'import_changes', 'settings', 'audit_log'] as $table) {
            $this->assertContains($table, $dump->exportedTables());
        }
    }

    public function test_wrong_password_or_altered_archive_is_refused_before_any_write(): void
    {
        $path = $this->export();
        $db = $this->trial();

        try {
            $this->restorer($db)->restore($path, 'mauvais-mot-de-passe');
            $this->fail('Mot de passe incorrect accepté.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Mot de passe incorrect', $e->getMessage());
        }

        // Une table modifiée (même chiffrée avec le bon mot de passe) ne correspond plus au manifeste.
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('base/tags.json', "[]\n");
        $zip->setEncryptionName('base/tags.json', ZipArchive::EM_AES_256, self::PASSWORD);
        $zip->close();
        try {
            $this->restorer($db)->restore($path, self::PASSWORD);
            $this->fail('Archive altérée acceptée.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Empreinte incorrecte pour la table tags', $e->getMessage());
        }
        $this->assertSame(0, $db->table('bottles')->count());
        $this->assertSame([], File::allFiles($this->tmp.'/restaure'));
    }

    public function test_restore_refuses_a_database_with_content_or_an_older_schema(): void
    {
        $path = $this->export();
        $db = $this->trial();
        $this->restorer($db)->restore($path, self::PASSWORD);

        File::cleanDirectory($this->tmp.'/restaure');
        try {
            $this->restorer($db)->restore($path, self::PASSWORD);
            $this->fail('Restauration par-dessus une collection acceptée.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('contient déjà des données', $e->getMessage());
        }

        $db = $this->trial();
        $db->table('migrations')->orderByDesc('id')->limit(1)->delete();
        try {
            $this->restorer($db)->restore($path, self::PASSWORD);
            $this->fail('Schéma ancien accepté.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('pas à jour', $e->getMessage());
        }
    }

    public function test_an_existing_different_file_is_never_overwritten(): void
    {
        $path = $this->export();
        $db = $this->trial();
        $first = (string) DB::table('media')->value('path');
        mkdir(dirname($this->tmp.'/restaure/'.$first), 0700, true);
        file_put_contents($this->tmp.'/restaure/'.$first, 'autre contenu');

        $this->expectExceptionMessage('Un fichier différent existe déjà');
        try {
            $this->restorer($db)->restore($path, self::PASSWORD);
        } finally {
            $this->assertSame('autre contenu', file_get_contents($this->tmp.'/restaure/'.$first));
            $this->assertSame(0, $db->table('bottles')->count());
        }
    }

    public function test_console_commands_round_trip_and_refuse_a_readable_password_file(): void
    {
        $pw = $this->tmp.'/mot-de-passe';
        file_put_contents($pw, self::PASSWORD."\n");
        chmod($pw, 0644);
        $this->artisan('app:export', ['--dir' => $this->tmp.'/exports', '--password-file' => $pw])->assertFailed();

        chmod($pw, 0600);
        $this->assertSame(0, Artisan::call('app:export', ['--dir' => $this->tmp.'/exports', '--password-file' => $pw]), Artisan::output());
        $this->assertTrue(AuditLog::query()->where('action', 'export.created')->exists());
        $file = glob($this->tmp.'/exports/*.zip')[0];

        $this->trial();
        $code = Artisan::call('app:restore-export', ['file' => $file, '--into' => self::TRIAL, '--files-dir' => $this->tmp.'/restaure', '--password-file' => $pw]);
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('tables et empreintes identiques', $output);
        // Jamais la base courante comme base d'essai.
        $current = DB::selectOne('select database() as db')->db;
        $this->artisan('app:restore-export', ['file' => $file, '--into' => $current, '--files-dir' => $this->tmp.'/restaure', '--password-file' => $pw])->assertFailed();
    }

    public static function routes(): array
    {
        return [
            ['GET', '/gestion/api/exports'],
            ['POST', '/gestion/api/exports'],
            ['GET', '/gestion/api/exports/entretemps-export-20261220-120000.zip'],
            ['DELETE', '/gestion/api/exports/entretemps-export-20261220-120000.zip'],
        ];
    }

    #[DataProvider('routes')]
    public function test_export_routes_require_totp_and_a_recent_confirmation(string $method, string $uri): void
    {
        $this->json($method, $uri)->assertUnauthorized();
        $noTotp = User::query()->create(['name' => 'Sans TOTP', 'email' => 'sans-totp@test.invalid', 'password' => 'mot-de-passe-sans-totp']);
        $this->actingAs($noTotp)->json($method, $uri)->assertForbidden();
        $this->actingAs($this->admin)->json($method, $uri)->assertStatus(423);
    }

    public function test_create_list_download_and_delete_are_journaled(): void
    {
        $confirmed = fn () => $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);

        $confirmed()->postJson('/gestion/api/exports', ['password' => 'court', 'password_confirmation' => 'court'])->assertUnprocessable();
        $confirmed()->postJson('/gestion/api/exports', ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD.'x'])->assertUnprocessable();

        $name = $confirmed()->postJson('/gestion/api/exports', ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertCreated()->json('export.name');
        $this->assertMatchesRegularExpression('/^entretemps-export-\d{8}-\d{6}\.zip$/', $name);
        $confirmed()->getJson('/gestion/api/exports')->assertOk()->assertJsonPath('exports.0.name', $name)
            ->assertJsonPath('exports.0.sha256', hash_file('sha256', Exporter::directory().'/'.$name));

        $response = $confirmed()->get('/gestion/api/exports/'.$name);
        $response->assertOk()->assertHeader('Content-Type', 'application/zip');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));

        // Aucun autre fichier du disque n'est accessible par ces routes.
        file_put_contents($this->tmp.'/app/private/secret.txt', 'x');
        foreach (['secret.txt', '..', 'entretemps-export-1.zip', 'entretemps-export-20261220-120000.zip.sha256'] as $bad) {
            $confirmed()->get('/gestion/api/exports/'.rawurlencode($bad))->assertNotFound();
        }

        $confirmed()->deleteJson('/gestion/api/exports/'.$name)->assertOk();
        $this->assertFileDoesNotExist(Exporter::directory().'/'.$name);
        $this->assertFileDoesNotExist(Exporter::directory().'/'.$name.'.sha256');
        $this->assertSame(
            ['export.created', 'export.downloaded', 'export.deleted'],
            AuditLog::query()->where('action', 'like', 'export.%')->orderBy('id')->pluck('action')->all(),
        );
    }
}
