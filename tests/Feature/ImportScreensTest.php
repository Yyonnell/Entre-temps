<?php

namespace Tests\Feature;

use App\Import\ImportSafety;
use App\Models\Bottle;
use App\Models\ImportBatch;
use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;
use ZipArchive;

/** Lot 1c-2 : API des écrans de revue des imports (dossiers d'exemple fictifs uniquement). */
class ImportScreensTest extends TestCase
{
    use RefreshDatabase;

    private const CATALOGUE = 'docs/import/exemple/exemple-fictif.etimport';

    private const NOTES = 'docs/import/exemple/exemple-fictif-notes.etimport';

    private const VAL = 'val-ombre-reserve-12';

    private const RHUM = 'rhum-anse-claire-vieux';

    private User $admin;

    private FakeImportSafety $safety;

    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
        Storage::fake('local');
        $this->app->instance(ImportSafety::class, $this->safety = new FakeImportSafety);
        $this->admin = $this->makeAdmin();
    }

    protected function tearDown(): void
    {
        foreach (ImportBatch::query()->pluck('storage_path')->filter() as $dir) {
            File::deleteDirectory($dir);
        }
        foreach ($this->tmp as $file) {
            File::delete($file);
        }
        parent::tearDown();
    }

    private function zip(string $dir): UploadedFile
    {
        $path = sys_get_temp_dir().'/etif-'.uniqid().'.zip';
        $this->tmp[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $root = base_path($dir);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $zip->addFile($file->getPathname(), substr($file->getPathname(), strlen($root) + 1));
        }
        $zip->close();

        return new UploadedFile($path, 'dossier.zip', 'application/zip', null, true);
    }

    private function upload(string $dir = self::CATALOGUE): string
    {
        return $this->actingAs($this->admin)
            ->post('/gestion/api/imports', ['archive' => $this->zip($dir)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('batch.id');
    }

    /** Corps d'application tel que l'écran l'envoie : fiches et empreintes de revue. */
    private function body(string $batch, array $records, array $extra = []): array
    {
        $items = collect($this->actingAs($this->admin)->getJson("/gestion/api/imports/{$batch}")->json('items'))->keyBy('recordId');

        return ['records' => $records, 'tokens' => collect($records)->mapWithKeys(fn ($r) => [$r => $items[$r]['reviewToken']])->all()] + $extra;
    }

    private function confirmed(): static
    {
        return $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
    }

    public static function routes(): array
    {
        $u = '00000000-0000-4000-8000-000000000000';

        return [
            ['GET', '/gestion/api/imports'],
            ['POST', '/gestion/api/imports'],
            ['GET', "/gestion/api/imports/{$u}"],
            ['DELETE', "/gestion/api/imports/{$u}"],
            ['GET', "/gestion/api/imports/{$u}/items/x/media/m1"],
            ['PUT', "/gestion/api/imports/{$u}/items/x"],
            ['PUT', "/gestion/api/imports/{$u}/items/x/target"],
            ['POST', "/gestion/api/imports/{$u}/refresh"],
            ['POST', "/gestion/api/imports/{$u}/apply"],
            ['GET', "/gestion/api/imports/{$u}/revert"],
            ['POST', "/gestion/api/imports/{$u}/revert"],
        ];
    }

    #[DataProvider('routes')]
    public function test_import_routes_require_admin(string $method, string $uri): void
    {
        $this->json($method, $uri)->assertUnauthorized();
    }

    #[DataProvider('routes')]
    public function test_import_routes_require_confirmed_totp(string $method, string $uri): void
    {
        $user = User::query()->create(['name' => 'X', 'email' => 'x@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $this->actingAs($user)->json($method, $uri)->assertForbidden();
    }

    public function test_review_pages_are_served_to_the_admin_only(): void
    {
        $this->get('/gestion/imports')->assertRedirect();
        $this->actingAs($this->admin)->get('/gestion/imports')->assertOk()->assertHeader('Cache-Control');
        $this->actingAs($this->admin)->get('/gestion/imports/00000000-0000-4000-8000-000000000000')->assertOk();
        $this->actingAs($this->admin)->get('/gestion/imports/pas-un-uuid')->assertNotFound();
    }

    public function test_upload_analyses_without_writing_to_the_collection(): void
    {
        $id = $this->upload();
        $this->assertSame(0, Bottle::query()->count());
        $this->assertSame([], $this->safety->backups);

        $r = $this->actingAs($this->admin)->getJson("/gestion/api/imports/{$id}")->assertOk();
        $r->assertJsonPath('batch.status', 'ready_for_review');
        $items = collect($r->json('items'))->keyBy('recordId');
        $this->assertSame('pending', $items[self::VAL]['status']);
        $this->assertSame('draft', $items[self::RHUM]['status']);
        $this->assertNotEmpty($r->json('categories'));
        $this->actingAs($this->admin)->getJson('/gestion/api/imports')->assertJsonPath('batches.0.id', $id);
    }

    public function test_upload_rejects_a_file_that_is_not_a_zip(): void
    {
        $this->actingAs($this->admin)
            ->post('/gestion/api/imports', ['archive' => UploadedFile::fake()->create('x.txt', 3, 'text/plain')], ['Accept' => 'application/json'])
            ->assertUnprocessable();
        $this->assertSame(0, ImportBatch::query()->count());
    }

    public function test_staged_media_are_served_only_when_declared(): void
    {
        $id = $this->upload();
        $base = "/gestion/api/imports/{$id}/items/".self::VAL.'/media';
        $this->actingAs($this->admin)->get("{$base}/m2")->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->admin)->get("{$base}/m9")->assertNotFound();
        $this->actingAs($this->admin)->get("/gestion/api/imports/{$id}/items/inconnu/media/m1")->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->get("{$base}/m2")->assertUnauthorized();
    }

    public function test_a_draft_is_corrected_directly_and_rechecked(): void
    {
        $id = $this->upload();
        $url = "/gestion/api/imports/{$id}/items/".self::RHUM;

        $this->actingAs($this->admin)->putJson($url, ['changes' => ['private.market_price_chf' => 80]])->assertStatus(422);
        $this->actingAs($this->admin)->putJson($url, ['changes' => ['identity.abv' => ['x']]])->assertStatus(422);

        $this->actingAs($this->admin)->putJson($url, ['changes' => ['preparation_status' => 'ready', 'identity.batch' => 'Lot 7']])
            ->assertOk()
            ->assertJsonPath('item.status', 'pending')
            ->assertJsonPath('item.identity.batch', 'Lot 7');
        $this->assertSame(0, Bottle::query()->count());
    }

    public function test_apply_and_revert_need_a_recent_confirmation(): void
    {
        $id = $this->upload();
        $body = $this->body($id, [self::VAL], ['approve_media' => [], 'publish' => true]);

        $this->actingAs($this->admin)->postJson("/gestion/api/imports/{$id}/apply", $body)->assertStatus(423);
        $this->assertSame(0, Bottle::query()->count());

        $this->confirmed()->postJson("/gestion/api/imports/{$id}/apply", $body)->assertOk()
            ->assertJsonPath('result.applied', [self::VAL])
            ->assertJsonPath('batch.revertible', true);
        $this->assertSame(1, Bottle::query()->count());
        $this->assertCount(1, $this->safety->backups);

        $this->app['session']->flush();
        $this->actingAs($this->admin)->getJson("/gestion/api/imports/{$id}/revert")->assertOk()
            ->assertJsonPath('revertible', true)
            ->assertJsonCount(1, 'plan.remove_bottles');
        $this->actingAs($this->admin)->postJson("/gestion/api/imports/{$id}/revert")->assertStatus(423);
        $this->assertSame(1, Bottle::query()->count());

        $this->confirmed()->postJson("/gestion/api/imports/{$id}/revert")->assertOk();
        $this->assertSame(0, Bottle::query()->count());
        $this->assertCount(2, $this->safety->backups);
    }

    public function test_notes_are_listed_without_private_values_in_the_review(): void
    {
        $catalogue = $this->upload();
        $this->confirmed()->postJson("/gestion/api/imports/{$catalogue}/apply", $this->body($catalogue, [self::VAL]))->assertOk();
        $notes = $this->upload(self::NOTES);

        $item = collect($this->actingAs($this->admin)->getJson("/gestion/api/imports/{$notes}")->json('items'))->first();
        $this->assertSame('attach', $item['decision']);
        $this->assertIsInt($item['private']['ratings']);
        $this->assertArrayNotHasKey('payload', $item);
    }

    public function test_abandon_deletes_only_a_batch_never_applied(): void
    {
        $id = $this->upload();
        $dir = ImportBatch::query()->where('uuid', $id)->value('storage_path');
        $this->assertDirectoryExists($dir);
        $this->actingAs($this->admin)->deleteJson("/gestion/api/imports/{$id}")->assertOk();
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertSame(0, ImportBatch::query()->count());

        $applied = $this->upload();
        $this->confirmed()->postJson("/gestion/api/imports/{$applied}/apply", $this->body($applied, [self::VAL]))->assertOk();
        $this->actingAs($this->admin)->deleteJson("/gestion/api/imports/{$applied}")->assertStatus(409);
    }

    public function test_confirmation_page_returns_to_the_import_review(): void
    {
        $back = '/gestion/imports/00000000-0000-4000-8000-000000000000';
        $this->actingAs($this->admin)->get('/gestion/confirmer?retour='.urlencode($back))->assertOk()
            ->assertSessionHas('url.intended', url($back));
    }

    public function test_apply_requires_the_review_tokens(): void
    {
        $id = $this->upload();
        $this->confirmed()->postJson("/gestion/api/imports/{$id}/apply", ['records' => [self::VAL]])->assertUnprocessable();
        $this->confirmed()->postJson("/gestion/api/imports/{$id}/apply", ['records' => [self::VAL], 'tokens' => [self::VAL => str_repeat('0', 64)]])
            ->assertOk()->assertJsonPath('result.applied', []);
        $this->assertSame(0, Bottle::query()->count());
    }

    public function test_target_is_chosen_among_matches_only_and_notes_can_be_reanalysed(): void
    {
        $notes = $this->upload(self::NOTES);
        $catalogue = $this->upload();
        $this->confirmed()->postJson("/gestion/api/imports/{$catalogue}/apply", $this->body($catalogue, [self::VAL]))->assertOk();
        $this->actingAs($this->admin)->postJson("/gestion/api/imports/{$notes}/refresh")->assertOk()->assertJsonPath('counts.pending', 1);

        $again = $this->upload();
        $bottle = Bottle::query()->firstOrFail();
        $url = "/gestion/api/imports/{$again}/items/".self::VAL.'/target';
        $this->actingAs($this->admin)->putJson($url, ['bottle' => '00000000-0000-4000-8000-000000000000'])->assertUnprocessable();
        $this->actingAs($this->admin)->putJson($url, ['bottle' => $bottle->uuid])->assertOk()
            ->assertJsonPath('item.decision', 'update')->assertJsonPath('item.chosenTarget', $bottle->uuid);
    }

    public function test_an_imported_visual_can_be_approved_later_in_the_collection(): void
    {
        $id = $this->upload();
        $this->confirmed()->postJson("/gestion/api/imports/{$id}/apply", $this->body($id, [self::VAL]))->assertOk();
        $bottle = Bottle::query()->firstOrFail();
        $bottle->media()->where('kind', 'harmonized')->update(['guest_visible' => false, 'needs_owner_review' => true, 'is_primary' => false]);
        $media = $bottle->media()->where('kind', 'harmonized')->first();

        $this->actingAs($this->admin)->getJson("/gestion/api/collection/bottles/{$bottle->uuid}")
            ->assertJsonPath('bottle.photos.1.needsReview', true);
        $this->actingAs($this->admin)->postJson("/gestion/api/collection/bottles/{$bottle->uuid}/visuals/{$media->uuid}/approve")->assertOk();
        $this->assertSame(0, $bottle->media()->where('needs_owner_review', true)->count());
        $this->assertSame(3, $bottle->media()->where('kind', 'harmonized')->where('guest_visible', true)->count());
        $this->actingAs($this->admin)->postJson("/gestion/api/collection/bottles/{$bottle->uuid}/visuals/{$media->uuid}/approve")->assertNotFound();
    }
}
