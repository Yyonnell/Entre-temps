<?php

namespace Tests\Feature;

use App\Import\ImportSafety;
use App\Models\Bottle;
use App\Models\User;
use App\Services\CardAccess;
use App\Support\BottlePhoto;
use App\Support\RecentAuth;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;
use ZipArchive;

/**
 * Clôture du lot 1 (fil de coordination, 24.12) : parcours complet sur données fictives,
 * de bout en bout par les écrans d'administration :
 * import du catalogue (visuel détouré transparent) puis des notes, export, annulation de
 * l'import, restauration de l'export (fiche, notes et transparence revenues, accès maintenus),
 * puis retour arrière vers l'état d'avant la restauration.
 */
class ParcoursFictifLot1Test extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'phrase-de-passe-export-42';

    private const VAL = 'val-ombre-reserve-12';

    private string $tmp;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/et-parcours-'.bin2hex(random_bytes(4));
        mkdir($this->tmp.'/storage/app/private', 0700, true);
        $this->app->useStoragePath($this->tmp.'/storage');
        Config::set('filesystems.disks.local.root', $this->tmp.'/storage/app/private');
        Storage::forgetDisk('local');
        $this->app->instance(ImportSafety::class, new FakeImportSafety);
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    private function admin(): static
    {
        return $this->actingAs($this->admin)->withSession([RecentAuth::CONFIRMED => time(), RecentAuth::STRONG => time()]);
    }

    /** Copie du dossier d'exemple ; le visuel harmonisé y devient un détourage transparent (gabarit et-transparent-v1). */
    private function catalogue(): string
    {
        $dir = $this->tmp.'/catalogue';
        File::copyDirectory(base_path('docs/import/exemple/exemple-fictif.etimport'), $dir);
        $img = imagecreatetruecolor(300, 500);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagefilledrectangle($img, 110, 20, 190, 480, imagecolorallocatealpha($img, 150, 90, 30, 0));
        $webp = $dir.'/media/'.self::VAL.'/harmonise.webp';
        imagewebp($img, $webp, 100);

        $recordFile = $dir.'/records/'.self::VAL.'.json';
        $record = json_decode((string) file_get_contents($recordFile), true);
        foreach ($record['media'] as &$m) {
            if ($m['id'] === 'm2') {
                $m = array_merge($m, ['sha256' => hash_file('sha256', $webp), 'bytes' => filesize($webp), 'width' => 300, 'height' => 500]);
                $m['processing']['template'] = 'et-transparent-v1';
            }
        }
        unset($m);
        file_put_contents($recordFile, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $manifest = json_decode((string) file_get_contents($dir.'/manifest.json'), true);
        foreach ($manifest['records'] as &$r) {
            $r['sha256'] = hash_file('sha256', $dir.'/'.$r['file']);
        }
        unset($r);
        file_put_contents($dir.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $dir;
    }

    private function upload(string $dir): string
    {
        $path = $this->tmp.'/'.uniqid('dossier-').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $zip->addFile($file->getPathname(), substr($file->getPathname(), strlen($dir) + 1));
        }
        $zip->close();

        return $this->admin()->post('/gestion/api/imports', ['archive' => new UploadedFile($path, 'dossier.zip', 'application/zip', null, true)], ['Accept' => 'application/json'])
            ->assertCreated()->json('batch.id');
    }

    /** Applique toutes les fiches prêtes du dossier, avec leurs empreintes de revue. */
    private function apply(string $batch, bool $publish = true): void
    {
        $items = collect($this->admin()->getJson("/gestion/api/imports/{$batch}")->assertOk()->json('items'));
        $ready = $items->filter(fn ($i) => in_array($i['decision'] ?? null, ['create', 'update', 'attach'], true) || ($i['blocking'] ?? []) === []);
        $records = $ready->pluck('recordId')->values()->all();
        $this->assertNotEmpty($records);
        $media = $items->mapWithKeys(fn ($i) => [$i['recordId'] => collect($i['media'] ?? [])->where('kind', 'harmonized')->pluck('id')->values()->all()])
            ->filter()->all();
        $this->admin()->postJson("/gestion/api/imports/{$batch}/apply", [
            'records' => $records,
            'tokens' => $ready->mapWithKeys(fn ($i) => [$i['recordId'] => $i['reviewToken']])->all(),
            'approve_media' => $media,
            'publish' => $publish,
        ])->assertOk();
    }

    private function restore(string $name): void
    {
        $token = $this->admin()->postJson('/gestion/api/restaurations/analyse', ['source' => 'export', 'id' => $name, 'password' => self::PASSWORD])
            ->assertOk()->json('preview.token');
        $this->admin()->postJson('/gestion/api/restaurations', ['source' => 'export', 'id' => $name, 'password' => self::PASSWORD, 'confirmation' => 'RESTAURER', 'preview' => $token])->assertOk();
    }

    private function valBottle(): ?Bottle
    {
        return Bottle::query()->where('name', 'like', 'Val d%Ombre%')->first();
    }

    public function test_catalogue_notes_export_revert_restore_and_rollback_with_transparency(): void
    {
        $users = DB::table('users')->count();
        [, $guest] = app(CardAccess::class)->createLink('Invités');

        // 1. Catalogue puis notes.
        $catalogue = $this->upload($this->catalogue());
        $this->apply($catalogue);
        $val = $this->valBottle();
        $this->assertNotNull($val);
        $visual = $val->media()->where('kind', 'harmonized')->where('variant', 'detail')->firstOrFail();
        $this->assertTrue((bool) $visual->has_alpha);

        $notes = $this->upload(base_path('docs/import/exemple/exemple-fictif-notes.etimport'));
        $this->admin()->postJson("/gestion/api/imports/{$notes}/refresh")->assertOk();
        $this->apply($notes, false);
        $notesCount = DB::table('owner_bottle_notes')->where('bottle_id', $val->id)->count() + DB::table('owner_ratings')->where('bottle_id', $val->id)->count();
        $this->assertGreaterThan(0, $notesCount);

        // 2. Export de cet état.
        $name = $this->admin()->postJson('/gestion/api/exports', ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertCreated()->json('export.name');

        // 3. Annulation de l'import du catalogue : la fiche disparaît.
        $this->admin()->postJson("/gestion/api/imports/{$notes}/revert")->assertOk();
        $this->admin()->postJson("/gestion/api/imports/{$catalogue}/revert")->assertOk();
        $this->assertNull($this->valBottle());
        $afterRevert = Bottle::query()->orderBy('id')->pluck('name')->all();

        // 4. Restauration : fiche, notes et visuel transparent reviennent ; accès maintenus.
        $this->restore($name);
        $val = $this->valBottle();
        $this->assertNotNull($val);
        $this->assertSame($notesCount, DB::table('owner_bottle_notes')->where('bottle_id', $val->id)->count() + DB::table('owner_ratings')->where('bottle_id', $val->id)->count());
        $visual = $val->media()->where('kind', 'harmonized')->where('variant', 'detail')->firstOrFail();
        $this->assertTrue((bool) $visual->has_alpha);
        $this->assertTrue(BottlePhoto::hasTransparency(BottlePhoto::decode($this->tmp.'/storage/app/private/'.$visual->path)));
        $this->admin()->getJson('/gestion/api/collection/bottles')->assertOk();
        $this->assertSame($users, DB::table('users')->count());
        $this->assertNotNull(app(CardAccess::class)->openSession($guest));

        // 5. Retour arrière vers l'état d'avant la restauration (import annulé).
        $snapshot = (string) $this->admin()->getJson('/gestion/api/restaurations/derniere')->json('last.snapshot');
        $this->restore($snapshot);
        $this->assertNull($this->valBottle());
        $this->assertSame($afterRevert, Bottle::query()->orderBy('id')->pluck('name')->all());
    }
}
