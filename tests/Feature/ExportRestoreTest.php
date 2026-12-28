<?php

namespace Tests\Feature;

use App\Backup\Exporter;
use App\Backup\ExportFormat;
use App\Backup\IncompleteExport;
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
use Illuminate\Support\Str;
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
        mkdir($this->tmp.'/storage/app/private', 0700, true);
        mkdir($this->tmp.'/restaure', 0700, true);
        $this->app->useStoragePath($this->tmp.'/storage');
        Config::set('filesystems.disks.local.root', $this->tmp.'/storage/app/private');
        Storage::forgetDisk('local');

        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();

        // Lot d'import avec son dossier : le chemin absolu doit suivre l'hébergement.
        $dir = $this->tmp.'/storage/app/private/imports/lot-essai';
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

    /** Réécrit une table de l'archive et son empreinte dans le manifeste (archive cohérente, mais fausse). */
    private function forge(string $path, string $table, callable $edit, array $dropped = []): void
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->setPassword(self::PASSWORD);
        $manifest = json_decode((string) $zip->getFromName('manifeste.json'), true);
        $rows = $edit(json_decode((string) $zip->getFromName("base/{$table}.json"), true));
        $json = TableDump::encode($rows);
        $manifest['tables'][$table]['columns'] = array_values(array_diff($manifest['tables'][$table]['columns'], $dropped));
        $manifest['tables'][$table]['rows'] = count($rows);
        $manifest['tables'][$table]['sha256'] = hash('sha256', $json);
        foreach (["base/{$table}.json" => $json, 'manifeste.json' => json_encode($manifest)] as $name => $content) {
            $zip->addFromString($name, $content);
            $zip->setEncryptionName($name, ZipArchive::EM_AES_256, self::PASSWORD);
        }
        $zip->close();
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

        $source = new TableDump(DB::connection(), $this->tmp.'/storage/app/private');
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
            $this->assertSame(hash_file('sha256', $this->tmp.'/storage/app/private/'.$p), hash_file('sha256', $this->tmp.'/restaure/'.$p));
        }
        $this->assertSame($this->tmp.'/restaure/imports/lot-essai', $db->table('import_batches')->value('storage_path'));
        $this->assertFileEquals($this->tmp.'/storage/app/private/imports/lot-essai/media/photo.jpg', $this->tmp.'/restaure/imports/lot-essai/media/photo.jpg');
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

    public function test_only_whitelisted_tables_are_exported_and_every_table_is_classified(): void
    {
        $dump = new TableDump(DB::connection(), $this->tmp.'/storage/app/private');
        // Classement : chaque table est soit dans la liste blanche, soit exclue avec sa raison.
        foreach ($dump->tables() as $table) {
            $this->assertTrue(
                in_array($table, ExportFormat::TABLES, true) xor array_key_exists($table, ExportFormat::EXCLUDED),
                "Table {$table} à classer : ExportFormat::TABLES ou ExportFormat::EXCLUDED (avec sa raison).",
            );
        }
        $this->assertSame([], array_intersect(ExportFormat::TABLES, array_keys(ExportFormat::EXCLUDED)));
        $this->assertSame(ExportFormat::TABLES, array_values(array_intersect(ExportFormat::TABLES, $dump->exportedTables())));

        // Une nouvelle table, même non classée, n'est jamais exportée d'office.
        $db = $this->trial();
        $db->getSchemaBuilder()->create('secrets_futurs', function ($t) {
            $t->id();
            $t->string('jeton');
        });
        $db->table('secrets_futurs')->insert(['jeton' => 'JETON-FUTUR-SENSIBLE']);
        $this->assertNotContains('secrets_futurs', (new TableDump($db, $this->tmp.'/restaure'))->exportedTables());
        $path = (new Exporter($db, $this->tmp.'/restaure'))->create(self::PASSWORD, $this->tmp.'/exports')['path'];
        $zip = new ZipArchive;
        $zip->open($path);
        $this->assertFalse($zip->locateName('base/secrets_futurs.json'));
        $zip->setPassword(self::PASSWORD);
        $this->assertStringNotContainsString('secrets_futurs', (string) $zip->getFromName('manifeste.json'));
        $zip->close();
    }

    public function test_final_check_failure_rolls_back_tables_and_removes_restored_files(): void
    {
        $path = $this->export();
        // Archive cohérente mais fausse : les catégories disparaissent, les bouteilles y renvoient encore.
        $this->forge($path, 'categories', fn (array $rows) => []);
        $db = $this->trial();
        $before = $db->table('categories')->count();

        try {
            $this->restorer($db)->restore($path, self::PASSWORD);
            $this->fail('Intégrité référentielle rompue acceptée.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Intégrité référentielle rompue', $e->getMessage());
            $this->assertStringContainsString('bottles.category_id → categories', $e->getMessage());
        }
        $this->assertSame(0, $db->table('bottles')->count());
        $this->assertSame($before, $db->table('categories')->count());
        $this->assertSame([], File::allFiles($this->tmp.'/restaure', true));
    }

    public function test_missing_media_refuse_a_complete_export_or_mark_it_durably_incomplete(): void
    {
        $lost = (string) DB::table('media')->value('path');
        unlink($this->tmp.'/storage/app/private/'.$lost);

        try {
            (new Exporter)->create(self::PASSWORD, $this->tmp.'/exports');
            $this->fail('Export présenté comme complet malgré une photo absente.');
        } catch (IncompleteExport $e) {
            $this->assertSame([$lost], $e->missing);
        }
        $this->assertSame([], glob($this->tmp.'/exports/*.zip') ?: []);

        $r = (new Exporter)->create(self::PASSWORD, $this->tmp.'/exports', true);
        $this->assertFalse($r['complete']);
        $this->assertStringContainsString('entretemps-export-incomplet-', basename($r['path']));
        $zip = new ZipArchive;
        $zip->open($r['path']);
        $this->assertStringStartsWith('!!! EXPORT INCOMPLET', (string) $zip->getFromName('LISEZMOI.txt'));
        $zip->setPassword(self::PASSWORD);
        $manifest = json_decode((string) $zip->getFromName('manifeste.json'), true);
        $zip->close();
        $this->assertFalse($manifest['complete']);
        $this->assertSame([$lost], $manifest['missing_files']);

        $report = $this->restorer($this->trial())->restore($r['path'], self::PASSWORD);
        $this->assertFalse($report['complete']);
    }

    /** Exporteur dont la liste de fichiers change entre le contrôle préalable et l'écriture. */
    private function shifting(array $first, array $then): Exporter
    {
        return new class($first, $then) extends Exporter
        {
            private int $calls = 0;

            public function __construct(private array $first, private array $then)
            {
                parent::__construct();
            }

            protected function files(): array
            {
                $files = parent::files();

                return array_values(array_merge($files, $this->calls++ === 0 ? $this->first : $this->then));
            }
        };
    }

    /** @return array{0: bool, 1: list<string>} complet ? et fichiers manquants, lus dans le manifeste */
    private function manifestOf(string $path): array
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->setPassword(self::PASSWORD);
        $m = json_decode((string) $zip->getFromName('manifeste.json'), true);
        $zip->close();

        return [$m['complete'], $m['missing_files']];
    }

    public function test_a_file_vanishing_during_the_export_is_refused_or_named_incomplete_like_its_manifest(): void
    {
        // Disparu pendant l'écriture, sans autorisation : refus, aucune archive laissée.
        try {
            $this->shifting([], ['media/fantome.webp'])->create(self::PASSWORD, $this->tmp.'/exports');
            $this->fail('Archive devenue incomplète acceptée.');
        } catch (IncompleteExport $e) {
            $this->assertSame(['media/fantome.webp'], $e->missing);
        }
        $this->assertSame([], array_values(array_diff(scandir($this->tmp.'/exports'), ['.', '..'])));

        // Avec autorisation : nom « incomplet » et manifeste concordants.
        $r = $this->shifting([], ['media/fantome.webp'])->create(self::PASSWORD, $this->tmp.'/exports', true);
        $this->assertStringContainsString('-incomplet-', basename($r['path']));
        $this->assertSame([false, ['media/fantome.webp']], $this->manifestOf($r['path']));

        // Manquant au contrôle mais présent à l'écriture : l'archive est complète et nommée comme telle.
        $r = $this->shifting(['media/fantome.webp'], [])->create(self::PASSWORD, $this->tmp.'/exports', true);
        $this->assertTrue($r['complete']);
        $this->assertStringNotContainsString('incomplet', basename($r['path']));
        $this->assertSame([true, []], $this->manifestOf($r['path']));
        $this->assertSame([], glob($this->tmp.'/exports/.export-en-cours-*') ?: []);
    }

    public function test_trial_files_directory_is_isolated_from_current_storage_and_symlinks(): void
    {
        $refused = [
            $this->tmp.'/storage/app/private/essai',
            $this->tmp.'/storage',
            $this->tmp,
            base_path('storage/essai'),
            $this->tmp.'/absent',
        ];
        mkdir($this->tmp.'/storage/app/private/essai');
        mkdir($this->tmp.'/autre');
        symlink($this->tmp.'/autre', $this->tmp.'/lien');
        $refused[] = $this->tmp.'/lien';
        $refused[] = $this->tmp.'/lien/';
        mkdir($this->tmp.'/plein');
        file_put_contents($this->tmp.'/plein/x', 'x');
        $refused[] = $this->tmp.'/plein';
        foreach ($refused as $dir) {
            try {
                Restorer::checkTrialDirectory($dir);
                $this->fail("Dossier d'essai accepté à tort : {$dir}");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        Restorer::checkTrialDirectory($this->tmp.'/autre');

        // Un sous-dossier remplacé par un lien symbolique ne permet pas d'écrire ailleurs.
        $path = $this->export();
        $db = $this->trial();
        mkdir($this->tmp.'/ailleurs');
        symlink($this->tmp.'/ailleurs', $this->tmp.'/restaure/media');
        try {
            $this->restorer($db)->restore($path, self::PASSWORD);
            $this->fail('Écriture à travers un lien symbolique acceptée.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Lien symbolique refusé', $e->getMessage());
        }
        $this->assertSame([], File::allFiles($this->tmp.'/ailleurs', true));
        $this->assertSame(0, $db->table('bottles')->count());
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

    public function test_two_hosts_round_trip_with_neutral_links_and_an_older_archive_keeps_the_history_principal(): void
    {
        $bottle = DB::table('bottles')->first();
        $owner = DB::table('hosts')->where('is_owner', true)->value('id') ?? DB::table('hosts')->insertGetId(['is_owner' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hosts')->where('id', $owner)->update(['user_id' => $this->admin->id]);
        $secondUser = User::query()->create(['name' => 'Hôte', 'email' => 'second@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $second = DB::table('hosts')->insertGetId(['user_id' => $secondUser->id, 'display_name' => 'Hôte fictif B', 'is_owner' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('owner_ratings')->insert(['bottle_id' => $bottle->id, 'host_id' => $second, 'rated_on' => '2026-12-20', 'score_100' => 66, 'liked_signals' => '["fruite"]', 'comment' => 'Avis B', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('host_bottle_notes')->insert(['host_id' => $second, 'bottle_id' => $bottle->id, 'favorite' => true, 'repurchase_intent' => 'maybe', 'notes' => 'Note B', 'created_at' => now(), 'updated_at' => now()]);
        $principal = DB::table('owner_ratings')->whereNull('host_id')->count();
        // Lot 8b-2 : réglages de carte et exclusion d'une évaluation font partie de la sauvegarde.
        DB::table('hosts')->where('id', $second)->update(['card_comments' => true]);
        DB::table('owner_ratings')->where('host_id', $second)->update(['hidden_from_card' => true]);
        DB::table('settings')->updateOrInsert(['key' => 'show_owner_favorites'], ['value' => json_encode(true)]);

        $path = $this->export();
        // Une archive modifiée qui porterait un lien de compte n'est jamais reprise : restauration refusée, rien d'écrit.
        $forged = $this->tmp.'/forgee.zip';
        copy($path, $forged);
        $this->forge($forged, 'hosts', fn ($rows) => array_map(fn ($r) => ['user_id' => 999] + $r, $rows));
        $db = $this->trial();
        try {
            $this->restorer($db)->restore($forged, self::PASSWORD);
            $this->fail('lien de compte dans l\'archive accepté');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('hosts', $e->getMessage());
        }
        $this->assertSame(0, $db->table('hosts')->whereNotNull('user_id')->count());

        $db = $this->trial();
        $this->restorer($db)->restore($path, self::PASSWORD);

        $this->assertSame([null, null], $db->table('hosts')->orderBy('id')->pluck('user_id')->all());
        $this->assertSame('Hôte fictif B', $db->table('hosts')->where('id', $second)->value('display_name'));
        $b = $db->table('owner_ratings')->where('host_id', $second)->first();
        $this->assertSame([66, '["fruite"]', 'Avis B'], [(int) $b->score_100, $b->liked_signals, $b->comment]);
        $this->assertSame($principal, $db->table('owner_ratings')->whereNull('host_id')->count());
        $this->assertSame(1, (int) $db->table('hosts')->where('id', $second)->value('card_comments'));
        $this->assertSame(0, (int) $db->table('hosts')->where('id', $second)->value('card_scores'));
        $this->assertSame(1, (int) $b->hidden_from_card);
        $this->assertNotNull($db->table('settings')->where('key', 'show_owner_favorites')->value('value'));
        $note = $db->table('host_bottle_notes')->where('host_id', $second)->first();
        $this->assertSame([1, 'maybe', 'Note B'], [(int) $note->favorite, $note->repurchase_intent, $note->notes]);

        // Archive antérieure au lot 8b : ni hôtes ni colonne host_id ; tout l'historique reste principal.
        $this->forge($path, 'owner_ratings', fn ($rows) => array_values(array_map(fn ($r) => array_diff_key($r, ['host_id' => 1]), array_filter($rows, fn ($r) => $r['host_id'] === null))));
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->setPassword(self::PASSWORD);
        $manifest = json_decode((string) $zip->getFromName('manifeste.json'), true);
        foreach (['hosts', 'host_bottle_notes'] as $table) {
            unset($manifest['tables'][$table]);
            $zip->deleteName("base/{$table}.json");
        }
        if (isset($manifest['tables']['owner_ratings']['columns'])) {
            $manifest['tables']['owner_ratings']['columns'] = array_values(array_diff($manifest['tables']['owner_ratings']['columns'], ['host_id']));
        }
        $zip->addFromString('manifeste.json', json_encode($manifest));
        $zip->setEncryptionName('manifeste.json', ZipArchive::EM_AES_256, self::PASSWORD);
        $zip->close();

        $db = $this->trial();
        $this->restorer($db)->restore($path, self::PASSWORD);
        $this->assertSame(0, $db->table('hosts')->count());
        $this->assertSame(0, $db->table('host_bottle_notes')->count());
        $this->assertSame($principal, $db->table('owner_ratings')->whereNull('host_id')->count());
        $this->assertSame(0, $db->table('owner_ratings')->whereNotNull('host_id')->count());
    }

    public function test_notebook_tastings_and_favorites_round_trip_through_a_backup(): void
    {
        $bottle = DB::table('bottles')->first();
        $guestId = DB::table('guests')->insertGetId(['uuid' => (string) Str::uuid7(), 'email' => 'invite@exemple.ch', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('guest_tastings')->insert(['uuid' => (string) Str::uuid7(), 'guest_id' => $guestId, 'bottle_id' => $bottle->id, 'bottle_name' => $bottle->name, 'tasted_on' => '2025-12-20', 'rating' => 4, 'comment' => 'Souvenir de Noël', 'client_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('guest_favorites')->insert(['uuid' => (string) Str::uuid7(), 'guest_id' => $guestId, 'bottle_id' => $bottle->id, 'bottle_name' => $bottle->name, 'created_at' => now(), 'updated_at' => now()]);

        $path = $this->export();
        $db = $this->trial();
        $this->restorer($db)->restore($path, self::PASSWORD);

        $this->assertSame('invite@exemple.ch', $db->table('guests')->value('email'));
        $this->assertSame('Souvenir de Noël', $db->table('guest_tastings')->value('comment'));
        $this->assertSame((int) $bottle->id, (int) $db->table('guest_favorites')->value('bottle_id'));
    }

    public function test_profiles_round_trip_and_an_export_without_profiles_leaves_none_attached_to_a_reused_guest_id(): void
    {
        $alice = DB::table('guests')->insertGetId(['uuid' => (string) Str::uuid7(), 'email' => 'alice@exemple.ch', 'created_at' => now(), 'updated_at' => now()]);
        $bob = DB::table('guests')->insertGetId(['uuid' => (string) Str::uuid7(), 'email' => 'bob@exemple.ch', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('guest_profiles')->insert(['guest_id' => $alice, 'enabled' => true, 'corrections' => '{"fruite":5}', 'created_at' => now(), 'updated_at' => now()]);

        // Export moderne : le profil d'Alice revient tel quel, celui de Bob n'existe pas.
        $path = $this->export();
        $db = $this->trial();
        $this->restorer($db)->restore($path, self::PASSWORD);
        $this->assertSame((int) $alice, (int) $db->table('guest_profiles')->value('guest_id'));
        $this->assertSame(1, $db->table('guest_profiles')->count());

        // Export du lot 3c (invités, sans profils) restauré sur une base où un profil existe déjà pour l'ID de Bob.
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->setPassword(self::PASSWORD);
        $manifest = json_decode((string) $zip->getFromName('manifeste.json'), true);
        unset($manifest['tables']['guest_profiles']);
        $zip->deleteName('base/guest_profiles.json');
        $zip->addFromString('manifeste.json', json_encode($manifest));
        $zip->setEncryptionName('manifeste.json', ZipArchive::EM_AES_256, self::PASSWORD);
        $zip->close();

        $db = $this->trial();
        $db->table('guests')->insert(['id' => $bob, 'uuid' => (string) Str::uuid7(), 'email' => 'ancien@exemple.ch', 'created_at' => now(), 'updated_at' => now()]);
        $db->table('guest_profiles')->insert(['guest_id' => $bob, 'enabled' => true, 'corrections' => '{"boise":1}', 'created_at' => now(), 'updated_at' => now()]);
        $this->restorer($db)->restore($path, self::PASSWORD);

        $this->assertSame(['alice@exemple.ch', 'bob@exemple.ch'], $db->table('guests')->orderBy('id')->pluck('email')->all());
        $this->assertSame(0, $db->table('guest_profiles')->count());
    }

    public function test_an_export_from_before_immediate_registration_keeps_its_addresses_verified(): void
    {
        DB::table('guests')->insert(['uuid' => (string) Str::uuid7(), 'email' => 'ancien@exemple.ch', 'created_at' => now(), 'updated_at' => now()]);
        $current = $this->export();
        $db = $this->trial();
        $this->restorer($db)->restore($current, self::PASSWORD);
        $this->assertNull($db->table('guests')->value('email_verified_at'), 'une sauvegarde récente garde l’état exact');

        // Même archive, telle qu'elle aurait été écrite avant la colonne : adresse née d'un lien, donc prouvée.
        $this->forge($current, 'guests', fn (array $rows) => array_map(fn (array $r) => array_diff_key($r, ['email_verified_at' => true]), $rows), ['email_verified_at']);
        $db = $this->trial();
        $this->restorer($db)->restore($current, self::PASSWORD);
        $this->assertNotNull($db->table('guests')->value('email_verified_at'));
    }

    public function test_an_export_from_before_mon_carnet_still_restores_and_guest_sessions_are_purged(): void
    {
        $path = $this->export();
        // Archive antérieure au lot 3b : ni table guests ni entrée correspondante dans le manifeste.
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->setPassword(self::PASSWORD);
        $manifest = json_decode((string) $zip->getFromName('manifeste.json'), true);
        foreach (['guests', 'guest_tastings', 'guest_favorites', 'guest_profiles'] as $table) {
            unset($manifest['tables'][$table]);
            $zip->deleteName("base/{$table}.json");
        }
        $zip->addFromString('manifeste.json', json_encode($manifest));
        $zip->setEncryptionName('manifeste.json', ZipArchive::EM_AES_256, self::PASSWORD);
        $zip->close();

        $db = $this->trial();
        $guestId = $db->table('guests')->insertGetId(['uuid' => (string) Str::uuid7(), 'email' => 'invite@exemple.ch', 'created_at' => now(), 'updated_at' => now()]);
        $db->table('guest_sessions')->insert(['session_hash' => str_repeat('a', 64), 'guest_id' => $guestId, 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        $db->table('guest_login_links')->insert(['email' => 'invite@exemple.ch', 'token_hash' => str_repeat('b', 64), 'expires_at' => now()->addMinutes(5), 'created_at' => now(), 'updated_at' => now()]);
        $db->table('guest_profiles')->insert(['guest_id' => $guestId, 'enabled' => true, 'corrections' => '{"fruite":5}', 'created_at' => now(), 'updated_at' => now()]);

        $report = $this->restorer($db)->restore($path, self::PASSWORD);

        // Tables de Mon carnet absentes de l'archive : vidées, rien ne reste rattaché à un invité.
        foreach (['guests', 'guest_tastings', 'guest_favorites', 'guest_profiles'] as $table) {
            $this->assertSame(0, $db->table($table)->count(), $table);
        }

        $this->assertSame([], array_intersect(['guests', 'guest_tastings', 'guest_favorites'], array_column($report['tables'], 'table')));
        $this->assertGreaterThan(0, $db->table('bottles')->count());
        $this->assertSame(0, $db->table('guest_sessions')->count());
        $this->assertSame(0, $db->table('guest_login_links')->count());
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

    public function test_a_converted_wish_keeps_its_link_and_fiche_and_an_archive_without_these_columns_still_restores(): void
    {
        $bottle = DB::table('bottles')->orderBy('id')->first();
        DB::table('purchase_ideas')->insert([
            'uuid' => (string) Str::uuid7(), 'name' => 'Envie convertie', 'criteria' => '{"name":"Envie convertie"}', 'analysis' => '{"verdict":"À voir"}',
            'analysed_at' => now(), 'status' => 'achetee', 'reference_url' => 'https://exemple.ch/envie', 'bottle_id' => $bottle->id,
            'price_observations' => '[{"id":"0194","amount_chf":75,"volume_cl":70,"merchant":"Cave fictive","source_url":null,"observed_on":"2026-12-20","origin":"manual"}]',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Aller-retour : lien et fiche associée conservés (clé étrangère vérifiée au contrôle final).
        $path = $this->export();
        $db = $this->trial();
        $this->restorer($db)->restore($path, self::PASSWORD);
        $row = $db->table('purchase_ideas')->sole();
        $this->assertSame('https://exemple.ch/envie', $row->reference_url);
        $this->assertSame($bottle->uuid, $db->table('bottles')->where('id', $row->bottle_id)->value('uuid'));
        // Lot 9E : relevés de prix conservés tels quels.
        $this->assertSame([['id' => '0194', 'amount_chf' => 75, 'volume_cl' => 70, 'merchant' => 'Cave fictive', 'source_url' => null, 'observed_on' => '2026-12-20', 'origin' => 'manual']], json_decode($row->price_observations, true));

        // Archive du lot 4b (sans reference_url ni bottle_id) : restaurable, valeurs nulles.
        $this->forge($path, 'purchase_ideas', fn (array $rows) => array_map(fn (array $r) => array_diff_key($r, array_flip(['reference_url', 'bottle_id', 'price_observations'])), $rows));
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->setPassword(self::PASSWORD);
        $manifest = json_decode((string) $zip->getFromName('manifeste.json'), true);
        $manifest['tables']['purchase_ideas']['columns'] = array_values(array_diff($manifest['tables']['purchase_ideas']['columns'], ['reference_url', 'bottle_id', 'price_observations']));
        $zip->addFromString('manifeste.json', json_encode($manifest));
        $zip->setEncryptionName('manifeste.json', ZipArchive::EM_AES_256, self::PASSWORD);
        $zip->close();

        $db = $this->trial();
        $report = $this->restorer($db)->restore($path, self::PASSWORD);
        $this->assertContains(['table' => 'purchase_ideas', 'rows' => 1, 'ok' => true], $report['tables']);
        $row = $db->table('purchase_ideas')->sole();
        $this->assertSame('Envie convertie', $row->name);
        $this->assertNull($row->reference_url);
        $this->assertNull($row->bottle_id);
        $this->assertNull($row->price_observations);
    }

    public function test_wishlist_round_trips_and_an_export_from_before_it_empties_the_current_list(): void
    {
        $idea = fn (string $name) => [
            'uuid' => (string) Str::uuid7(), 'name' => $name, 'criteria' => '{"name":"'.$name.'"}', 'analysis' => '{"verdict":"À voir"}',
            'analysed_at' => now(), 'status' => 'envie', 'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('purchase_ideas')->insert($idea('Envie gardée'));

        // Aller-retour : la liste revient à l'identique, analyse comprise.
        $path = $this->export();
        $db = $this->trial();
        $report = $this->restorer($db)->restore($path, self::PASSWORD);
        $this->assertContains(['table' => 'purchase_ideas', 'rows' => 1, 'ok' => true], $report['tables']);
        $this->assertSame('{"verdict":"À voir"}', $db->table('purchase_ideas')->value('analysis'));

        // Une base qui n'a que des envies n'est pas « neuve ».
        $db = $this->trial();
        $db->table('purchase_ideas')->insert($idea('Envie seule'));
        try {
            $this->restorer($db)->restore($path, self::PASSWORD);
            $this->fail('Restauration par-dessus une liste d’envies acceptée.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('purchase_ideas', $e->getMessage());
        }

        // Archive antérieure au lot 4b (sans la table) remplaçant une collection qui a des envies.
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->setPassword(self::PASSWORD);
        $manifest = json_decode((string) $zip->getFromName('manifeste.json'), true);
        unset($manifest['tables']['purchase_ideas']);
        $zip->deleteName('base/purchase_ideas.json');
        $zip->addFromString('manifeste.json', json_encode($manifest));
        $zip->setEncryptionName('manifeste.json', ZipArchive::EM_AES_256, self::PASSWORD);
        $zip->close();

        $db = $this->trial();
        $this->restorer($db)->restore($path, self::PASSWORD);
        $db->table('purchase_ideas')->insert($idea('Envie actuelle'));
        $preview = collect($this->restorer($db)->analyse($path, self::PASSWORD)['tables'])->firstWhere('table', 'purchase_ideas');
        $this->assertSame(['table' => 'purchase_ideas', 'label' => 'Liste d’envies', 'current' => 1, 'restored' => 0], $preview);
        $this->restorer($db)->replace($path, self::PASSWORD);
        $this->assertSame(0, $db->table('purchase_ideas')->count());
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
        file_put_contents($this->tmp.'/storage/app/private/secret.txt', 'x');
        foreach (['secret.txt', '..', 'entretemps-export-1.zip', 'entretemps-export-20261220-120000.zip.sha256'] as $bad) {
            $confirmed()->get('/gestion/api/exports/'.rawurlencode($bad))->assertNotFound();
        }

        // Photo absente : refus explicite avec la liste, puis export marqué incomplet si demandé.
        $lost = (string) DB::table('media')->value('path');
        unlink($this->tmp.'/storage/app/private/'.$lost);
        $body = ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
        $confirmed()->postJson('/gestion/api/exports', $body)->assertUnprocessable()->assertJsonPath('missing', [$lost]);
        $incomplete = $confirmed()->postJson('/gestion/api/exports', $body + ['allow_incomplete' => true])
            ->assertCreated()->assertJsonPath('export.complete', false)->json('export.name');
        $this->assertStringContainsString('-incomplet-', $incomplete);
        $confirmed()->deleteJson('/gestion/api/exports/'.$incomplete)->assertOk();

        $confirmed()->deleteJson('/gestion/api/exports/'.$name)->assertOk();
        $this->assertFileDoesNotExist(Exporter::directory().'/'.$name);
        $this->assertFileDoesNotExist(Exporter::directory().'/'.$name.'.sha256');
        $this->assertSame(
            ['export.created', 'export.downloaded', 'export.created', 'export.deleted', 'export.deleted'],
            AuditLog::query()->where('action', 'like', 'export.%')->orderBy('id')->pluck('action')->all(),
        );
    }
}
