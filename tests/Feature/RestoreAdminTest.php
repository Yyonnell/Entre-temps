<?php

namespace Tests\Feature;

use App\Backup\Exporter;
use App\Import\ImportSafety;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\CardAccess;
use App\Support\RecentAuth;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

/**
 * Restauration depuis l'administration (clôture du lot 1, demande du 24.12) : contrôle
 * d'intégrité, aperçu des conséquences, confirmation renforcée, sauvegarde préalable et
 * retour arrière ; séparation nette avec l'import ETIF.
 */
class RestoreAdminTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'phrase-de-passe-export-42';

    private string $tmp;

    private User $admin;

    private FakeImportSafety $safety;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/et-restaure-'.bin2hex(random_bytes(4));
        mkdir($this->tmp.'/storage/app/private', 0700, true);
        $this->app->useStoragePath($this->tmp.'/storage');
        Config::set('filesystems.disks.local.root', $this->tmp.'/storage/app/private');
        Storage::forgetDisk('local');
        $this->app->instance(ImportSafety::class, $this->safety = new FakeImportSafety);

        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    private function exportName(): string
    {
        return basename((new Exporter)->create(self::PASSWORD)['path']);
    }

    /** Administrateur avec confirmation récente ; renforcée (mot de passe + code) si demandé. */
    private function admin(bool $strong = true): static
    {
        $session = [RecentAuth::CONFIRMED => time()];
        if ($strong) {
            $session[RecentAuth::STRONG] = time();
        }

        return $this->actingAs($this->admin)->withSession($session);
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return collect(['bottles', 'media', 'owner_ratings', 'acquisitions', 'users', 'card_access_links'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }

    public function test_preview_checks_integrity_and_shows_consequences_without_writing(): void
    {
        $name = $this->exportName();
        DB::table('bottles')->where('id', DB::table('bottles')->min('id'))->update(['name' => 'Nom modifié après export']);
        $before = $this->counts();

        $preview = $this->admin(false)->postJson('/gestion/api/restaurations/analyse', ['source' => 'export', 'id' => $name, 'password' => self::PASSWORD])
            ->assertOk()->json('preview');

        $bottles = collect($preview['tables'])->firstWhere('table', 'bottles');
        $this->assertSame(['table' => 'bottles', 'label' => 'Bouteilles', 'current' => $before['bottles'], 'restored' => $before['bottles']], $bottles);
        $this->assertTrue($preview['complete']);
        $this->assertSame($before, $this->counts());
        $this->assertSame(1, DB::table('bottles')->where('name', 'Nom modifié après export')->count());
        $this->assertSame([], $this->safety->backups);
    }

    public function test_restore_replaces_the_collection_keeps_accounts_and_links_and_can_be_rolled_back(): void
    {
        [, $token] = app(CardAccess::class)->createLink('Invités');
        $name = $this->exportName();
        $exported = DB::table('bottles')->orderBy('id')->pluck('name')->all();

        $ratings = DB::table('owner_ratings')->count();
        $this->assertGreaterThan(0, $ratings);

        // Après l'export : une fiche renommée, une évaluation supprimée.
        DB::table('bottles')->where('id', DB::table('bottles')->min('id'))->update(['name' => 'Renommée après export']);
        DB::table('owner_ratings')->where('id', DB::table('owner_ratings')->min('id'))->delete();
        $changed = DB::table('bottles')->orderBy('id')->pluck('name')->all();

        $r = $this->admin()->postJson('/gestion/api/restaurations', [
            'source' => 'export', 'id' => $name, 'password' => self::PASSWORD, 'confirmation' => 'RESTAURER',
        ])->assertOk();

        $this->assertSame($exported, DB::table('bottles')->orderBy('id')->pluck('name')->all());
        $this->assertSame($ratings, DB::table('owner_ratings')->count());
        foreach (DB::table('media')->pluck('path') as $p) {
            $this->assertFileExists($this->tmp.'/storage/app/private/'.$p);
        }
        // Compte, liens invités : intacts ; sauvegarde SQL puis sauvegarde préalable complète.
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame(1, DB::table('card_access_links')->count());
        $this->assertNotNull(app(CardAccess::class)->openSession($token));
        $this->assertSame(['avant-restauration'], $this->safety->backups);
        $snapshot = $r->json('snapshot');
        $this->assertFileExists(Exporter::directory().'/'.$snapshot);
        $this->assertSame($snapshot, $r->json('last.snapshot'));
        $this->assertTrue($r->json('last.snapshotAvailable'));
        $this->assertSame('restore.applied', AuditLog::query()->latest('id')->value('action'));

        // Retour arrière : la sauvegarde préalable remet l'état d'avant la restauration.
        $this->admin()->postJson('/gestion/api/restaurations', [
            'source' => 'export', 'id' => $snapshot, 'password' => self::PASSWORD, 'confirmation' => 'RESTAURER',
        ])->assertOk();
        $this->assertSame($changed, DB::table('bottles')->orderBy('id')->pluck('name')->all());
        $this->assertSame($ratings - 1, DB::table('owner_ratings')->count());
        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_strong_confirmation_and_typed_phrase_are_required(): void
    {
        $name = $this->exportName();
        $before = $this->counts();
        $body = ['source' => 'export', 'id' => $name, 'password' => self::PASSWORD, 'confirmation' => 'RESTAURER'];

        // Passkey ou confirmation simple : insuffisant pour remplacer la collection.
        $this->admin(false)->postJson('/gestion/api/restaurations', $body)->assertStatus(423)->assertJsonPath('error', 'strong_confirmation_required');
        $this->admin()->postJson('/gestion/api/restaurations', ['confirmation' => 'restaurer'] + $body)->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $this->admin()->postJson('/gestion/api/restaurations', array_diff_key($body, ['confirmation' => 1]))->assertUnprocessable();
        $this->assertSame($before, $this->counts());
        $this->assertSame([], $this->safety->backups);
    }

    public function test_wrong_password_altered_archive_or_bad_source_change_nothing(): void
    {
        $name = $this->exportName();
        DB::table('bottles')->where('id', DB::table('bottles')->min('id'))->update(['name' => 'État actuel']);
        $before = $this->counts();
        $apply = fn (array $b) => $this->admin()->postJson('/gestion/api/restaurations', $b + ['source' => 'export', 'id' => $name, 'password' => self::PASSWORD, 'confirmation' => 'RESTAURER']);

        $apply(['password' => 'mauvais-mot-de-passe'])->assertUnprocessable();
        $analyse = fn (array $b) => $this->admin()->postJson('/gestion/api/restaurations/analyse', $b + ['source' => 'export', 'password' => self::PASSWORD]);
        foreach (['../secret.zip', 'entretemps-export-1.zip', 'secret.txt'] as $bad) {
            $analyse(['id' => $bad])->assertUnprocessable();
        }
        $analyse(['source' => 'upload', 'id' => str_repeat('a', 32)])->assertUnprocessable();

        // Archive altérée (une photo modifiée) : refusée à l'aperçu comme à l'application.
        $zip = new ZipArchive;
        $zip->open(Exporter::directory().'/'.$name);
        $zip->setPassword(self::PASSWORD);
        $photo = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->first(fn ($n) => str_starts_with((string) $n, 'fichiers/'));
        $this->assertNotNull($photo);
        $zip->addFromString($photo, 'altéré');
        $zip->setEncryptionName($photo, ZipArchive::EM_AES_256, self::PASSWORD);
        $zip->close();
        $analyse(['id' => $name])->assertUnprocessable()->assertJsonPath('errors.password.0', fn ($m) => str_contains($m, 'altéré'));
        $apply([])->assertUnprocessable()->assertJsonPath('errors.password.0', fn ($m) => str_contains($m, 'Rien n’a été modifié'));

        $this->assertSame($before, $this->counts());
        $this->assertSame(1, DB::table('bottles')->where('name', 'État actuel')->count());
    }

    public function test_uploaded_backup_can_be_checked_and_restored_then_is_removed(): void
    {
        $path = Exporter::directory().'/'.$this->exportName();
        DB::table('bottles')->where('id', DB::table('bottles')->min('id'))->update(['name' => 'Avant téléversement']);

        $token = $this->admin(false)->post('/gestion/api/restaurations/televersement', [
            'archive' => new UploadedFile($path, 'sauvegarde.zip', 'application/zip', null, true),
        ], ['Accept' => 'application/json'])->assertCreated()->json('token');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token);
        $stored = $this->tmp.'/storage/app/private/restaurations/'.$token.'.zip';
        $this->assertSame(0600, fileperms($stored) & 0777);

        $this->admin(false)->postJson('/gestion/api/restaurations/analyse', ['source' => 'upload', 'id' => $token, 'password' => self::PASSWORD])->assertOk();
        $this->admin()->postJson('/gestion/api/restaurations', ['source' => 'upload', 'id' => $token, 'password' => self::PASSWORD, 'confirmation' => 'RESTAURER'])
            ->assertOk()->assertJsonPath('last.source', 'archive téléversée');
        $this->assertSame(0, DB::table('bottles')->where('name', 'Avant téléversement')->count());
        $this->assertFileDoesNotExist($stored);
    }

    public function test_backup_and_etif_package_are_never_confused(): void
    {
        $backup = Exporter::directory().'/'.$this->exportName();
        $this->admin(false)->post('/gestion/api/imports', ['archive' => new UploadedFile($backup, 'sauvegarde.zip', 'application/zip', null, true)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'sauvegarde complète') && str_contains($m, 'Restaurer'));

        $etif = $this->tmp.'/etif.zip';
        $zip = new ZipArchive;
        $zip->open($etif, ZipArchive::CREATE);
        $zip->addFromString('lot/manifest.json', '{}');
        $zip->close();
        $token = $this->admin(false)->post('/gestion/api/restaurations/televersement', ['archive' => new UploadedFile($etif, 'lot.zip', 'application/zip', null, true)], ['Accept' => 'application/json'])
            ->assertCreated()->json('token');
        $this->admin(false)->postJson('/gestion/api/restaurations/analyse', ['source' => 'upload', 'id' => $token, 'password' => self::PASSWORD])
            ->assertUnprocessable()->assertJsonPath('errors.password.0', fn ($m) => str_contains($m, 'import ETIF'));
    }

    /** @return list<array{0: string, 1: string}> */
    public static function routes(): array
    {
        return [
            ['GET', '/gestion/api/restaurations/derniere'],
            ['POST', '/gestion/api/restaurations/televersement'],
            ['POST', '/gestion/api/restaurations/analyse'],
            ['POST', '/gestion/api/restaurations'],
        ];
    }

    #[DataProvider('routes')]
    public function test_restore_routes_require_totp_and_a_recent_confirmation(string $method, string $uri): void
    {
        $this->json($method, $uri)->assertUnauthorized();
        $noTotp = User::query()->create(['name' => 'Sans TOTP', 'email' => 'sans-totp@test.invalid', 'password' => 'mot-de-passe-sans-totp']);
        $this->actingAs($noTotp)->json($method, $uri)->assertForbidden();
        $this->actingAs($this->admin)->json($method, $uri)->assertStatus(423);
    }

    public function test_last_restore_reports_strong_confirmation_state(): void
    {
        $this->admin(false)->getJson('/gestion/api/restaurations/derniere')->assertOk()->assertJsonPath('strong', false)->assertJsonPath('last', null);
        $this->admin()->getJson('/gestion/api/restaurations/derniere')->assertOk()->assertJsonPath('strong', true)->assertJsonPath('confirmation', 'RESTAURER');
    }
}
