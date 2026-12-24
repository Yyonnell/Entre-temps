<?php

namespace Tests\Feature;

use App\Ai\AiSettings;
use App\Ai\ProposalApplier;
use App\Backup\Exporter;
use App\Import\ImportSafety;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\User;
use App\Services\CardAccess;
use App\Support\RecentAuth;
use App\Support\WriteLock;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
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

    /** Contrôle puis application, comme l'écran : le jeton d'aperçu accompagne la confirmation. */
    private function restore(string $source, string $id, array $extra = []): TestResponse
    {
        $token = $this->admin()->postJson('/gestion/api/restaurations/analyse', ['source' => $source, 'id' => $id, 'password' => self::PASSWORD])
            ->assertOk()->json('preview.token');

        return $this->admin()->postJson('/gestion/api/restaurations', $extra + [
            'source' => $source, 'id' => $id, 'password' => self::PASSWORD, 'confirmation' => 'RESTAURER', 'preview' => $token,
        ]);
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

        $r = $this->restore('export', $name)->assertOk();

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
        $this->restore('export', $snapshot)->assertOk();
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

        $analyse = fn (array $b) => $this->admin()->postJson('/gestion/api/restaurations/analyse', $b + ['source' => 'export', 'password' => self::PASSWORD]);
        foreach (['../secret.zip', 'entretemps-export-1.zip', 'secret.txt'] as $bad) {
            $analyse(['id' => $bad])->assertUnprocessable();
        }
        $analyse(['source' => 'upload', 'id' => str_repeat('a', 32)])->assertUnprocessable();
        $analyse(['id' => $name, 'password' => 'mauvais-mot-de-passe'])->assertUnprocessable();
        $token = $analyse(['id' => $name])->assertOk()->json('preview.token');
        $exports = count(glob(Exporter::directory().'/*.zip') ?: []);
        $apply(['password' => 'mauvais-mot-de-passe', 'preview' => $token])->assertUnprocessable()
            ->assertJsonPath('errors.password.0', fn ($m) => str_contains($m, 'Mot de passe incorrect') && str_contains($m, 'Rien n’a été modifié'));
        $this->assertCount($exports, glob(Exporter::directory().'/*.zip') ?: [], 'aucune sauvegarde préalable avec un mauvais mot de passe');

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
        // L'aperçu obtenu avant l'altération est périmé : l'archive n'est plus celle qui a été contrôlée.
        $apply(['preview' => $token])->assertStatus(409)->assertJsonPath('error', 'stale_preview');
        $apply([])->assertUnprocessable()->assertJsonValidationErrors('preview');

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

        $this->restore('upload', $token)->assertOk()->assertJsonPath('last.source', 'archive téléversée');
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

    /**
     * Réécrit l'archive : manifeste modifié, entrées ajoutées (chiffrées ou non) ou retirées.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $manifest
     * @param  array<string, string>  $add
     * @param  list<string>  $remove
     */
    private function tamper(string $name, callable $manifest, array $add = [], array $remove = [], bool $encrypt = true): void
    {
        $zip = new ZipArchive;
        $zip->open(Exporter::directory().'/'.$name);
        $zip->setPassword(self::PASSWORD);
        foreach ($remove as $entry) {
            if (str_ends_with($entry, '*')) {
                // Préfixe : toutes les entrées qui commencent ainsi.
                foreach (range($zip->numFiles - 1, 0) as $i) {
                    if (str_starts_with((string) $zip->getNameIndex($i), rtrim($entry, '*'))) {
                        $zip->deleteIndex($i);
                    }
                }
            } else {
                $zip->deleteName($entry);
            }
        }
        $add['manifeste.json'] = json_encode($manifest(json_decode((string) $zip->getFromName('manifeste.json'), true)));
        foreach ($add as $entry => $content) {
            $zip->addFromString($entry, $content);
            $encrypted = $encrypt || $entry === 'manifeste.json';
            $zip->setEncryptionName($entry, $encrypted ? ZipArchive::EM_AES_256 : ZipArchive::EM_NONE, $encrypted ? self::PASSWORD : null);
        }
        $zip->close();
    }

    /** @return array<string, array{0: callable(self, string): void, 1: string}> */
    public static function forgedArchives(): array
    {
        return [
            'table obligatoire omise' => [fn (self $t, string $n) => $t->tamper($n, function ($m) {
                unset($m['tables']['owner_ratings']);

                return $m;
            }, [], ['base/owner_ratings.json']), 'table(s) absente(s)'],
            'fichier hors des dossiers autorisés' => [fn (self $t, string $n) => $t->tamper($n, function ($m) {
                $m['files'][] = ['path' => 'exports/piege.zip', 'sha256' => hash('sha256', 'x'), 'bytes' => 1];

                return $m;
            }, ['fichiers/exports/piege.zip' => 'x']), 'Chemin de fichier refusé'],
            'chemin non canonique' => [fn (self $t, string $n) => $t->tamper($n, function ($m) {
                $m['files'][] = ['path' => 'media/./piege.webp', 'sha256' => hash('sha256', 'x'), 'bytes' => 1];

                return $m;
            }, ['fichiers/media/./piege.webp' => 'x']), 'Chemin de fichier refusé'],
            'fichier déclaré deux fois' => [fn (self $t, string $n) => $t->tamper($n, function ($m) {
                $m['files'][] = $m['files'][0];

                return $m;
            }), 'deux fois'],
            'entrée inattendue' => [fn (self $t, string $n) => $t->tamper($n, fn ($m) => $m, ['base/secrets.json' => '[]']), 'Entrée inattendue'],
            'entrée non chiffrée' => [fn (self $t, string $n) => $t->tamper($n, fn ($m) => $m, ['tableur/collection.csv' => 'a;b'], [], false), 'non chiffrée'],
            'photo référencée absente' => [fn (self $t, string $n) => $t->tamper($n, function ($m) {
                $m['files'] = array_values(array_filter($m['files'], fn ($f) => ! str_starts_with($f['path'], 'media/')));

                return $m;
            }, [], ['fichiers/media/*']), 'Photo référencée mais absente'],
        ];
    }

    #[DataProvider('forgedArchives')]
    public function test_forged_archive_is_refused_before_any_change(callable $forge, string $expected): void
    {
        $name = $this->exportName();
        $before = $this->counts();
        $forge($this, $name);
        $this->admin()->postJson('/gestion/api/restaurations/analyse', ['source' => 'export', 'id' => $name, 'password' => self::PASSWORD])
            ->assertUnprocessable()->assertJsonPath('errors.password.0', fn ($m) => str_contains($m, $expected));
        $this->assertSame($before, $this->counts());
        $this->assertSame([], $this->safety->backups);
    }

    public function test_incomplete_current_collection_or_source_is_refused_without_writing(): void
    {
        $name = $this->exportName();
        DB::table('bottles')->where('id', DB::table('bottles')->min('id'))->update(['name' => 'État actuel']);
        $before = $this->counts();

        // Photo actuelle manquante : la sauvegarde préalable serait incomplète.
        $lost = $this->tmp.'/storage/app/private/'.DB::table('media')->value('path');
        $bytes = (string) file_get_contents($lost);
        unlink($lost);
        $exports = glob(Exporter::directory().'/*.zip') ?: [];
        $this->restore('export', $name)->assertUnprocessable()->assertJsonPath('errors.password.0', fn ($m) => str_contains($m, 'sauvegarde préalable serait incomplète'));
        $this->assertSame($exports, glob(Exporter::directory().'/*.zip') ?: []);
        $this->assertSame($before, $this->counts());
        $this->assertSame(1, DB::table('bottles')->where('name', 'État actuel')->count());

        // Source incomplète (photo manquante dès l'export) : refusée elle aussi.
        $incomplete = basename((new Exporter)->create(self::PASSWORD, null, true)['path']);
        file_put_contents($lost, $bytes);
        $this->restore('export', $incomplete)->assertUnprocessable()->assertJsonPath('errors.password.0', fn ($m) => str_contains($m, 'Sauvegarde incomplète'));
        $this->assertSame(1, DB::table('bottles')->where('name', 'État actuel')->count());
    }

    public function test_preview_is_bound_to_the_source_and_the_collection_state(): void
    {
        $name = $this->exportName();
        $token = $this->admin()->postJson('/gestion/api/restaurations/analyse', ['source' => 'export', 'id' => $name, 'password' => self::PASSWORD])->json('preview.token');
        $body = ['source' => 'export', 'id' => $name, 'password' => self::PASSWORD, 'confirmation' => 'RESTAURER'];

        // La collection change après l'aperçu (autre onglet, photo, archivage…) : aperçu périmé.
        DB::table('bottles')->where('id', DB::table('bottles')->min('id'))->update(['name' => 'Modifiée après l’aperçu', 'updated_at' => now()->addMinute()]);
        $this->admin()->postJson('/gestion/api/restaurations', $body + ['preview' => $token])->assertStatus(409)->assertJsonPath('error', 'stale_preview');
        // Jeton falsifié, ou d'une autre sauvegarde.
        $this->admin()->postJson('/gestion/api/restaurations', $body + ['preview' => time().'.'.str_repeat('0', 64)])->assertStatus(409);
        $other = $this->exportName();
        $otherToken = $this->admin()->postJson('/gestion/api/restaurations/analyse', ['source' => 'export', 'id' => $other, 'password' => self::PASSWORD])->json('preview.token');
        $this->admin()->postJson('/gestion/api/restaurations', $body + ['preview' => $otherToken])->assertStatus(409);
        $this->assertSame(1, DB::table('bottles')->where('name', 'Modifiée après l’aperçu')->count());
        $this->assertSame([], $this->safety->backups);
    }

    public function test_restore_empties_the_ai_queue_bound_to_the_replaced_state(): void
    {
        $name = $this->exportName();
        $bottle = DB::table('bottles')->orderBy('id')->first();
        $job = DB::table('ai_jobs')->insertGetId(['uuid' => (string) Str::uuid(), 'bottle_id' => $bottle->id, 'kind' => 'identification', 'status' => 'en_cours', 'provider' => 'simule', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ai_proposals')->insert(['ai_job_id' => $job, 'bottle_id' => $bottle->id, 'field' => 'description', 'value' => '"x"', 'source_label' => 'test', 'confidence' => 0.5, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ai_ledger')->insert(['job_uuid' => (string) Str::uuid(), 'provider' => 'simule', 'entry' => 'reservation', 'amount_chf' => 0.25, 'created_at' => now()]);
        $this->admin()->postJson('/gestion/api/restaurations/analyse', ['source' => 'export', 'id' => $name, 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('preview.aiPurge', ['jobs' => 1, 'proposals' => 1]);
        $this->restore('export', $name)->assertOk();
        $this->assertSame([0, 0], [DB::table('ai_jobs')->count(), DB::table('ai_proposals')->count()]);
        // Le registre des coûts n'est ni exporté ni effacé : les plafonds restent durables.
        $this->assertSame(1, DB::table('ai_ledger')->count());
    }

    public function test_simulated_draft_stays_private_after_export_and_restore(): void
    {
        // Simulation : brouillon photo, valeurs simulées acceptées.
        AiSettings::put(['enabled' => true]);
        $img = imagecreatetruecolor(400, 600);
        imagefill($img, 0, 0, imagecolorallocate($img, 240, 240, 236));
        imagefilledrectangle($img, 150, 60, 250, 550, imagecolorallocate($img, 70, 40, 20));
        $file = $this->tmp.'/photo.png';
        imagepng($img, $file);
        $r = $this->admin()->post('/gestion/api/ia/photos', ['photos' => [new UploadedFile($file, 'photo.png', 'image/png', null, true)], 'category' => 'whisky'], ['Accept' => 'application/json'])->assertCreated();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 1);
        $uuid = $r->json('created.0.bottle');
        $job = $r->json('created.0.job');
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job}/decisions", ['accept' => ['name', 'abv'], 'refuse' => ['country', 'character', 'description']])->assertOk();

        // Export puis restauration : la fiche et ses marqueurs reviennent, la file IA (preuve) est vidée.
        $this->restore('export', $this->exportName())->assertOk();
        $bottle = Bottle::query()->where('uuid', $uuid)->firstOrFail();
        $this->assertSame(Bottle::DRAFT_SIMULATION, $bottle->draft_source);
        $this->assertSame(0, DB::table('ai_proposals')->count());

        // Valeurs simulées encore en place : ni sortie ni publication.
        $this->admin()->postJson("/gestion/api/ia/brouillons/{$uuid}/sortie-simulation")
            ->assertUnprocessable()->assertJsonPath('errors.bottle.0', fn ($m) => str_contains($m, 'sans preuve'));
        $this->admin()->putJson("/gestion/api/collection/bottles/{$uuid}", ['category' => 'whisky', 'name' => $bottle->name, 'published' => true])->assertUnprocessable();
        // Même après remplacement : sans preuve durable, la fiche reste définitivement privée.
        $bottle->forceFill(['name' => 'Nom vérifié', 'abv' => 46])->save();
        $this->admin()->postJson("/gestion/api/ia/brouillons/{$uuid}/sortie-simulation")->assertUnprocessable();
        $this->assertSame(Bottle::DRAFT_SIMULATION, $bottle->fresh()->draft_source);
        $this->assertSame(2, DB::table('field_provenance')->where('bottle_id', $bottle->id)->where('note', ProposalApplier::SIMULATION_NOTE)->count());
        $this->assertNull($bottle->fresh()->published_at);
        $this->assertFalse(Bottle::query()->onCard()->whereKey($bottle->id)->exists());
    }

    public function test_preview_detects_any_change_even_in_the_same_second_or_without_timestamp(): void
    {
        $name = $this->exportName();
        $body = ['source' => 'export', 'id' => $name, 'password' => self::PASSWORD, 'confirmation' => 'RESTAURER'];
        $analyse = fn () => $this->admin()->postJson('/gestion/api/restaurations/analyse', ['source' => 'export', 'id' => $name, 'password' => self::PASSWORD])->assertOk()->json('preview.token');

        // Même seconde : nombre de lignes, identifiant maximal et horodatage inchangés.
        $bottle = DB::table('bottles')->orderBy('id')->first();
        $token = $analyse();
        DB::table('bottles')->where('id', $bottle->id)->update(['name' => 'Même seconde', 'updated_at' => $bottle->updated_at]);
        $this->admin()->postJson('/gestion/api/restaurations', $body + ['preview' => $token])->assertStatus(409)->assertJsonPath('error', 'stale_preview');

        // Table sans horodatage, cardinalité constante.
        $axis = DB::table('axes')->orderBy('id')->first();
        $this->assertNotNull($axis);
        $token = $analyse();
        DB::table('axes')->where('id', $axis->id)->update(['label' => $axis->label.' modifié']);
        $this->admin()->postJson('/gestion/api/restaurations', $body + ['preview' => $token])->assertStatus(409);

        // Le journal d'audit (confirmation d'identité, refus…) ne périme pas l'aperçu.
        $token = $analyse();
        AuditLog::record('auth.recent_confirmed', null, []);
        $this->restore('export', $name)->assertOk();
        $this->assertSame(1, count($this->safety->backups));
    }

    public function test_preview_is_built_under_the_write_and_import_locks(): void
    {
        Config::set('entretemps.write_lock_wait', 0);
        $name = $this->exportName();
        Config::set('database.connections.concurrente', config('database.connections.'.DB::getDefaultConnection()));
        $other = DB::connection('concurrente');
        $analyse = fn () => $this->admin()->postJson('/gestion/api/restaurations/analyse', ['source' => 'export', 'id' => $name, 'password' => self::PASSWORD]);
        foreach ([WriteLock::NAME => 'autre opération est en cours', ImportSafety::LOCK => 'import est en cours'] as $lock => $message) {
            $this->assertSame(1, (int) $other->selectOne('SELECT GET_LOCK(?, 0) AS ok', [$lock])->ok);
            try {
                // Écriture ou import en cours : pas de bilan ni de jeton sur un état mouvant.
                $analyse()->assertUnprocessable()->assertJsonMissingPath('preview')
                    ->assertJsonPath('errors.password.0', fn ($m) => str_contains($m, $message));
            } finally {
                $other->selectOne('SELECT RELEASE_LOCK(?) AS ok', [$lock]);
            }
        }
        $other->disconnect();
        $analyse()->assertOk()->assertJsonPath('preview.complete', true);
    }

    public function test_admin_writes_wait_for_a_restore_and_never_interleave(): void
    {
        Config::set('entretemps.write_lock_wait', 0);
        $name = $this->exportName();
        $token = $this->admin()->postJson('/gestion/api/restaurations/analyse', ['source' => 'export', 'id' => $name, 'password' => self::PASSWORD])->assertOk()->json('preview.token');
        Config::set('database.connections.concurrente', config('database.connections.'.DB::getDefaultConnection()));
        $other = DB::connection('concurrente');
        // Une restauration en cours (autre requête) détient le verrou des écritures.
        $this->assertSame(1, (int) $other->selectOne('SELECT GET_LOCK(?, 0) AS ok', [WriteLock::NAME])->ok);
        try {
            $this->admin()->postJson('/gestion/api/collection/bottles', ['name' => 'Saisie pendant la restauration'])
                ->assertStatus(503)->assertJsonPath('error', 'restore_in_progress');
            $this->assertSame(0, DB::table('bottles')->where('name', 'Saisie pendant la restauration')->count());
            $this->admin()->postJson('/gestion/api/restaurations', ['source' => 'export', 'id' => $name, 'password' => self::PASSWORD, 'confirmation' => 'RESTAURER', 'preview' => $token])
                ->assertUnprocessable()->assertJsonPath('errors.password.0', fn ($m) => str_contains($m, 'autre opération est en cours'));
            $this->assertSame([], $this->safety->backups);
        } finally {
            $other->selectOne('SELECT RELEASE_LOCK(?) AS ok', [WriteLock::NAME]);
            $other->disconnect();
        }
        // Verrou libéré : les écritures reprennent (refus de validation, mais plus de 503).
        $this->admin()->postJson('/gestion/api/collection/bottles', [])->assertUnprocessable();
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
