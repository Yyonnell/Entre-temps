<?php

namespace Tests\Feature;

use App\Import\EtifValidator;
use App\Import\ImportAnalyzer;
use App\Import\ImportApplier;
use App\Import\ImportReverter;
use App\Import\ImportSafety;
use App\Import\PackageReader;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\ExternalRating;
use App\Models\FieldProvenance;
use App\Models\ImportBatch;
use App\Models\ImportItem;
use App\Models\Media;
use App\Models\OwnerRating;
use App\Models\Source;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/** Lot 1c-1 : moteur d'import ETIF (dossiers d'exemple fictifs uniquement). */
class ImportEngineTest extends TestCase
{
    use RefreshDatabase;

    private const CATALOGUE = 'docs/import/exemple/exemple-fictif.etimport';

    private const NOTES = 'docs/import/exemple/exemple-fictif-notes.etimport';

    private const VAL = 'val-ombre-reserve-12';

    /** @var list<string> */
    private array $tmp = [];

    private FakeImportSafety $safety;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
        Storage::fake('local');
        // Sauvegarde simulée (comptée) : la vraie commande est couverte par BackupRestoreTest.
        $this->app->instance(ImportSafety::class, $this->safety = new FakeImportSafety);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $dir) {
            File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    /** Copie modifiable d'un dossier d'exemple (empreintes de fiches recalculées). */
    private function copy(string $from, ?callable $edit = null, string $record = self::VAL): string
    {
        $dir = sys_get_temp_dir().'/etif-'.uniqid();
        File::copyDirectory(base_path($from), $dir);
        $this->tmp[] = $dir;
        if ($edit) {
            $m = json_decode(File::get("{$dir}/manifest.json"), true);
            foreach ($m['records'] as &$entry) {
                if ($entry['record_id'] === $record) {
                    $data = json_decode(File::get("{$dir}/{$entry['file']}"), true);
                    $edit($data);
                    File::put("{$dir}/{$entry['file']}", json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                    $entry['sha256'] = hash_file('sha256', "{$dir}/{$entry['file']}");
                }
            }
            File::put("{$dir}/manifest.json", json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        return $dir;
    }

    private function analyze(string $dir): ImportBatch
    {
        return app(ImportAnalyzer::class)->analyze($dir);
    }

    private function apply(ImportBatch $batch, array $options = [], ?array $ids = null): array
    {
        return app(ImportApplier::class)->apply($batch, $ids, $options);
    }

    private function importCatalogue(array $options = []): Bottle
    {
        $this->apply($this->analyze($this->copy(self::CATALOGUE)), $options);

        return Bottle::query()->where('import_record_id', self::VAL)->firstOrFail();
    }

    public function test_server_checks_match_the_node_validator_on_examples(): void
    {
        foreach ([self::CATALOGUE, self::NOTES] as $dir) {
            $r = (new EtifValidator)->validate(base_path($dir));
            $this->assertSame([], $r['errors'], $dir);
            foreach ($r['records'] as $id => $rec) {
                $this->assertSame([], $rec['errors'], "{$dir} {$id}");
            }
        }
    }

    public function test_decimal_abv_is_accepted_and_bad_hash_is_blocking(): void
    {
        $dir = $this->copy(self::CATALOGUE, fn (&$r) => $r['identity']['abv'] = 44.4);
        $this->assertSame([], (new EtifValidator)->validate($dir)['records'][self::VAL]['errors']);

        File::append("{$dir}/media/".self::VAL.'/original-1.jpg', 'x');
        $errors = (new EtifValidator)->validate($dir)['records'][self::VAL]['errors'];
        $this->assertContains('m1 : SHA-256 incorrect', $errors);
    }

    public function test_private_price_hidden_in_an_extension_blocks_the_record(): void
    {
        $batch = $this->analyze($this->copy(self::CATALOGUE, fn (&$r) => $r['x_market_price_chf'] = 85));
        $item = $batch->items()->where('record_id', self::VAL)->first();
        $this->assertSame('blocked', $item->status);
        $this->assertStringContainsString('x_market_price_chf', implode(' ', $item->errors()));
        $this->assertSame([], $this->apply($batch)['applied']);
        $this->assertSame(0, Bottle::query()->count());
    }

    public function test_catalogue_import_creates_the_full_record_and_skips_drafts(): void
    {
        $batch = $this->analyze($this->copy(self::CATALOGUE));
        $out = $this->apply($batch, ['validate_story' => [self::VAL], 'accept_external_ratings' => [self::VAL]]);
        $this->assertSame([self::VAL], $out['applied']);
        $this->assertSame(['rhum-anse-claire-vieux' => 'brouillon : à finaliser avant import'], $out['refused']);

        $b = Bottle::query()->where('import_record_id', self::VAL)->firstOrFail();
        $this->assertSame('Suisse', $b->country);
        $this->assertSame('official', $b->bottler_type);
        $this->assertSame(['whisky_style' => 'single_malt', 'peat_level' => 'none', 'non_chill_filtered' => true], $b->type_details);
        $this->assertNotNull($b->published_at);
        $this->assertNotNull($b->story_validated_at);
        $this->assertSame(4, $b->sources()->count());
        $this->assertSame(1, $b->externalRatings()->count());
        $this->assertGreaterThan(0, $b->fieldProvenance()->count());
        $this->assertSame(4, (int) $b->axisValues()->whereHas('axis', fn ($q) => $q->where('key', 'fruite'))->value('value'));

        $media = Media::query()->where('bottle_id', $b->id)->get();
        $this->assertFalse($media->firstWhere('kind', 'original')->guest_visible, 'original privé');
        $this->assertSame(3, $media->where('kind', 'harmonized')->where('guest_visible', true)->count());
        $harmonized = $media->where('kind', 'harmonized')->firstWhere('variant', 'master');
        $this->assertSame([1600, 2000], [$harmonized->width, $harmonized->height]);
        foreach ($media as $m) {
            $this->assertStringStartsWith('RIFF', Storage::disk('local')->get($m->path));
        }
        $this->assertSame('partially_applied', $batch->refresh()->status);
        $this->assertTrue($batch->revertible_until->between(now()->addDays(89), now()->addDays(91)));
    }

    public function test_generative_visual_needs_individual_approval(): void
    {
        $edit = function (&$r) {
            $r['media'][1]['processing']['method'] = 'generative_edit';
        };
        $this->apply($this->analyze($this->copy(self::CATALOGUE, $edit)));
        $b = Bottle::query()->firstOrFail();
        $this->assertSame(0, $b->media()->where('kind', 'harmonized')->where('guest_visible', true)->count());
        $this->assertSame(3, $b->media()->where('needs_owner_review', true)->count());
    }

    public function test_reimport_of_the_same_package_does_not_duplicate(): void
    {
        $this->importCatalogue();
        $batch = $this->analyze($this->copy(self::CATALOGUE));
        $item = $batch->items()->where('record_id', self::VAL)->first();
        $this->assertSame('update', $item->decision);
        $this->assertSame([], $item->diff);
        $this->apply($batch);
        $this->assertSame(1, Bottle::query()->count());
        $this->assertSame(2, Media::query()->whereNotNull('source_sha256')->distinct()->count('source_sha256'), 'mêmes images non dupliquées');
    }

    public function test_update_completes_empty_fields_but_never_overwrites_without_choice(): void
    {
        $b = $this->importCatalogue();
        $b->forceFill(['region' => 'Valeur de Lionel', 'cask' => null, 'status' => 'finished', 'published_at' => null])->save();

        $batch = $this->analyze($this->copy(self::CATALOGUE));
        $diff = collect($batch->items()->where('record_id', self::VAL)->first()->diff)->keyBy('field');
        $this->assertSame('replace', $diff['region']['action']);
        $this->assertSame('complete', $diff['cask']['action']);

        $this->apply($batch);
        $b->refresh();
        $this->assertSame('Valeur de Lionel', $b->region, 'champ rempli non remplacé sans choix');
        $this->assertNotNull($b->cask, 'champ vide complété');
        $this->assertSame('finished', $b->status, 'statut jamais modifié');
        $this->assertNull($b->published_at, 'publication jamais modifiée');
    }

    public function test_probable_duplicate_requires_a_decision(): void
    {
        $b = $this->importCatalogue();
        $b->forceFill(['import_package_id' => null, 'import_record_id' => null])->save();
        Media::query()->update(['source_sha256' => null]);

        $batch = $this->analyze($this->copy(self::CATALOGUE));
        $item = $batch->items()->where('record_id', self::VAL)->first();
        $this->assertNull($item->decision);
        $this->assertSame($b->uuid, $item->matches['probable'][0]['id']);
        $this->assertSame([self::VAL => 'doublon non tranché'], array_intersect_key($this->apply($batch)['refused'], [self::VAL => 1]));

        $this->apply($batch, ['decisions' => [self::VAL => 'skip']]);
        $this->assertSame('skipped', $item->refresh()->status);
        $this->assertSame(1, Bottle::query()->count());
    }

    public function test_notes_need_the_catalogue_first_and_matching_name_and_category(): void
    {
        $item = $this->analyze($this->copy(self::NOTES))->items()->first();
        $this->assertSame('blocked', $item->status);
        $this->assertStringContainsString('importer d\'abord la fiche de catalogue', implode(' ', $item->errors()));

        $this->importCatalogue();
        $wrong = $this->copy(self::NOTES, fn (&$r) => $r['target']['expected_name'] = 'Autre bouteille', 'notes-val-ombre-reserve-12');
        $item = $this->analyze($wrong)->items()->first();
        $this->assertSame('blocked', $item->status);
        $this->assertStringContainsString('nom attendu', implode(' ', $item->errors()));
    }

    public function test_notes_are_attached_without_duplicates_or_overwrite(): void
    {
        $b = $this->importCatalogue();
        $b->ownerNote()->create(['notes' => 'Note de Lionel existante']);

        $this->apply($this->analyze($this->copy(self::NOTES)));
        $b->refresh()->load('ownerNote');
        $this->assertSame(1, $b->ownerRatings()->count());
        $rating = $b->ownerRatings()->first();
        $this->assertSame(86, $rating->score_100);
        $this->assertSame(17.5, $rating->detail_20['palate']);
        $this->assertSame(8, $rating->value_for_money);
        $this->assertSame(1, $b->acquisitions()->count());
        $this->assertSame('month', $b->acquisitions()->first()->acquired_on_precision);
        $this->assertTrue($b->ownerNote->favorite);
        $this->assertSame('maybe', $b->ownerNote->repurchase_intent);
        $this->assertSame('82.00', $b->ownerNote->market_price_chf);
        $this->assertSame('Note de Lionel existante', $b->ownerNote->notes, 'valeur existante jamais remplacée');

        // Même dossier de notes renvoyé : rien n'est dupliqué.
        $this->apply($this->analyze($this->copy(self::NOTES)));
        $this->assertSame(1, $b->ownerRatings()->count());
        $this->assertSame(1, $b->acquisitions()->count());
    }

    public function test_private_imported_data_never_reaches_the_card(): void
    {
        $this->importCatalogue();
        $this->apply($this->analyze($this->copy(self::NOTES)));
        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        $body = $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $cookie)
            ->getJson('/api/card/bottles')->assertOk()->getContent();
        $this->assertStringContainsString('Val d', $body);
        foreach (['Caviste fictif', 'Exemple fictif de commentaire', '82.0', '"82"', ':82', 'market', 'favorite', 'import_record', 'excerpt'] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
    }

    public function test_revert_removes_only_what_the_import_wrote(): void
    {
        $existing = Bottle::query()->create(['uuid' => (string) Str::uuid7(), 'category_id' => Category::query()->where('slug', 'whisky')->value('id'), 'name' => 'Bouteille saisie à la main']);
        $this->importCatalogue();
        $batch = ImportBatch::query()->where('package_kind', 'catalogue')->firstOrFail();
        $files = Media::query()->pluck('path')->all();

        $plan = app(ImportReverter::class)->preview($batch);
        $this->assertSame(["Val d'Ombre Réserve 12 ans"], $plan['remove_bottles']);
        $this->assertSame(1, Bottle::query()->where('import_record_id', self::VAL)->count(), 'aperçu sans effet');

        app(ImportReverter::class)->revert($batch);
        $this->assertSame([$existing->id], Bottle::query()->pluck('id')->all());
        foreach ($files as $p) {
            Storage::disk('local')->assertMissing($p);
        }
        $this->assertSame('reverted', $batch->refresh()->status);
        $this->expectException(RuntimeException::class);
        app(ImportReverter::class)->revert($batch);
    }

    public function test_revert_keeps_a_bottle_with_later_history(): void
    {
        $b = $this->importCatalogue();
        $b->ownerRatings()->create(['rated_on' => now()->toDateString(), 'score_100' => 91, 'comment' => 'Après import']);
        $batch = ImportBatch::query()->firstOrFail();

        app(ImportReverter::class)->revert($batch);
        $b->refresh();
        $this->assertTrue($b->from_reverted_import);
        $this->assertNull($b->published_at, 'dépubliée');
        $this->assertSame(['Après import'], $b->ownerRatings()->pluck('comment')->all(), 'historique ultérieur préservé');
    }

    public function test_reverting_notes_keeps_later_and_earlier_owner_data(): void
    {
        $b = $this->importCatalogue();
        $before = $b->ownerRatings()->create(['rated_on' => '2024-01-01', 'score_100' => 70]);
        $notes = $this->analyze($this->copy(self::NOTES));
        $this->apply($notes);
        $later = $b->ownerRatings()->create(['rated_on' => '2026-12-20', 'score_100' => 95]);
        $b->ownerNote->update(['repurchase_intent' => 'yes']); // modifié par Lionel après l'import

        app(ImportReverter::class)->revert($notes);
        $this->assertEqualsCanonicalizing([$before->id, $later->id], OwnerRating::query()->pluck('id')->all());
        $this->assertSame(0, $b->acquisitions()->count());
        $this->assertDatabaseCount('bottles', 1);
    }

    public function test_revert_is_refused_after_the_retention_period(): void
    {
        $this->importCatalogue();
        $batch = ImportBatch::query()->firstOrFail();
        $this->travel(91)->days();
        $this->expectException(RuntimeException::class);
        app(ImportReverter::class)->revert($batch);
    }

    public function test_zip_is_read_defensively(): void
    {
        $make = function (array $files, ?callable $tweak = null): string {
            $path = sys_get_temp_dir().'/etif-'.uniqid().'.zip';
            $this->tmp[] = $path;
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::CREATE);
            foreach ($files as $name => $content) {
                $zip->addFromString($name, $content);
            }
            if ($tweak) {
                $tweak($zip);
            }
            $zip->close();

            return $path;
        };
        $target = fn () => $this->tmp[] = sys_get_temp_dir().'/etif-x-'.uniqid();

        foreach ([
            ['../evil.json' => '{}'],
            ['/abs.json' => '{}'],
            ['manifest.json' => '{}', 'script.php' => '<?php'],
        ] as $files) {
            try {
                PackageReader::extract($make($files), $target());
                $this->fail('archive acceptée à tort : '.implode(',', array_keys($files)));
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        $symlink = $make(['manifest.json' => '{}', 'lien.json' => '/etc/passwd'], function (ZipArchive $z) {
            $z->setExternalAttributesName('lien.json', ZipArchive::OPSYS_UNIX, (0120777 << 16));
        });
        try {
            PackageReader::extract($symlink, $target());
            $this->fail('lien symbolique accepté');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lien symbolique', $e->getMessage());
        }

        config(['entretemps.import_max_bytes' => 1000]);
        try {
            PackageReader::extract($make(['manifest.json' => str_repeat('a', 5000)]), $target());
            $this->fail('bombe zip acceptée');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('trop grande', $e->getMessage());
        }
        config(['entretemps.import_max_bytes' => 600 * 1024 * 1024]);

        // Dossier racine unique accepté, comme l'exemple zippé par un Mac.
        $files = [];
        foreach (File::allFiles(base_path(self::CATALOGUE)) as $f) {
            $files['exemple.etimport/'.$f->getRelativePathname()] = $f->getContents();
        }
        $dir = PackageReader::extract($make($files), $target());
        $this->assertSame([], (new EtifValidator)->validate($dir)['errors']);
    }

    public function test_console_check_reports_without_writing(): void
    {
        $this->artisan('import:run', ['action' => 'check', 'target' => base_path(self::CATALOGUE)])
            ->expectsOutputToContain('1 validable(s), 1 brouillon(s), 0 bloquée(s).')
            ->assertSuccessful();
        $this->assertDatabaseCount('import_batches', 0);
        $this->assertDatabaseCount('bottles', 0);
    }

    // --- Corrections de la revue ChatGPT (PR 13) ---

    public function test_backup_is_mandatory_for_apply_and_revert(): void
    {
        $this->importCatalogue();
        $this->assertSame(['avant-import'], $this->safety->backups);
        app(ImportReverter::class)->preview(ImportBatch::query()->firstOrFail());
        $this->assertCount(1, $this->safety->backups, 'un aperçu n’écrit rien et ne sauvegarde pas');

        $this->safety->failBackup = true;
        $batch = $this->analyze($this->copy(self::CATALOGUE));
        try {
            $this->apply($batch, ['decisions' => [self::VAL => 'create']]);
            $this->fail('application sans sauvegarde');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Sauvegarde', $e->getMessage());
        }
        $this->assertSame(1, Bottle::query()->count());
        try {
            app(ImportReverter::class)->revert(ImportBatch::query()->orderBy('id')->firstOrFail());
            $this->fail('annulation sans sauvegarde');
        } catch (RuntimeException) {
        }
        $this->assertSame(1, Bottle::query()->count());
    }

    public function test_only_one_import_runs_at_a_time(): void
    {
        $batch = $this->analyze($this->copy(self::CATALOGUE));
        config(['database.connections.autre' => config('database.connections.'.config('database.default'))]);
        $other = DB::connection('autre');
        $this->assertSame(1, (int) $other->selectOne('SELECT GET_LOCK(?, 0) AS ok', [ImportSafety::LOCK])->ok);
        try {
            $this->expectExceptionMessage('Un autre import est en cours');
            $this->apply($batch);
        } finally {
            $other->selectOne('SELECT RELEASE_LOCK(?) AS ok', [ImportSafety::LOCK]);
            $this->assertSame(0, Bottle::query()->count());
        }
    }

    public function test_duplicate_appearing_after_analysis_is_caught_at_apply_time(): void
    {
        $batch = $this->analyze($this->copy(self::CATALOGUE));
        $this->assertSame('create', $batch->items()->where('record_id', self::VAL)->value('decision'));
        // Entre l'analyse et l'application, Lionel saisit la même bouteille à la main.
        Bottle::query()->create([
            'uuid' => (string) Str::uuid7(), 'category_id' => Category::query()->where('slug', 'whisky')->value('id'),
            'name' => "Val d'Ombre Réserve 12 ans", 'brand' => "Val d'Ombre", 'expression' => 'Réserve', 'age_years' => 12,
            'batch' => 'Batch 7', 'volume_ml' => 700, 'abv' => 46,
        ]);
        $out = $this->apply($batch);
        $this->assertStringContainsString('doublon apparu', $out['refused'][self::VAL]);
        $this->assertSame(1, Bottle::query()->count());
        $item = $batch->items()->where('record_id', self::VAL)->first();
        $this->assertNull($item->decision, 'décision à reprendre');
        $this->assertNotEmpty($item->matches['probable']);
    }

    public function test_media_changed_after_analysis_is_refused(): void
    {
        $dir = $this->copy(self::CATALOGUE);
        $batch = $this->analyze($dir);
        $file = collect(File::allFiles($dir.'/media'))->first(fn ($f) => str_contains($f->getPathname(), self::VAL));
        File::put($file->getPathname(), File::get($file->getPathname()).'x');
        $out = $this->apply($batch);
        $this->assertStringContainsString('modifié ou absent', $out['refused'][self::VAL]);
        $this->assertSame(0, Bottle::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('media'), 'aucun fichier orphelin');
    }

    public function test_notes_blocked_at_analysis_attach_once_the_catalogue_is_imported(): void
    {
        $notes = $this->analyze($this->copy(self::NOTES));
        $this->assertSame('blocked', $notes->items()->first()->status);
        $b = $this->importCatalogue();
        $out = $this->apply($notes);
        $this->assertSame(['notes-val-ombre-reserve-12'], $out['applied'], json_encode($out, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $b->ownerRatings()->count());
    }

    public function test_reimport_with_update_does_not_duplicate_sources_ratings_or_notes(): void
    {
        $b = $this->importCatalogue(['accept_external_ratings' => [self::VAL]]);
        $this->apply($this->analyze($this->copy(self::NOTES)));
        $counts = fn () => [Source::query()->count(), ExternalRating::query()->count(), $b->ownerRatings()->count(), $b->acquisitions()->count(), Media::query()->count()];
        $before = $counts();

        $this->apply($this->analyze($this->copy(self::CATALOGUE)), ['accept_external_ratings' => [self::VAL]]);
        $this->apply($this->analyze($this->copy(self::NOTES)));
        $this->assertSame($before, $counts());
    }

    public function test_update_records_provenance_and_revert_restores_it(): void
    {
        $b = $this->importCatalogue();
        $b->forceFill(['cask' => null])->save();
        FieldProvenance::query()->where('bottle_id', $b->id)->where('field', 'identity.cask')->update(['certainty' => 'estimated', 'note' => 'avant']);
        $snapshot = fn () => FieldProvenance::query()->where('bottle_id', $b->id)->where('field', 'identity.cask')->first()->only(['certainty', 'note']);
        $before = $snapshot();

        $update = $this->analyze($this->copy(self::CATALOGUE, fn (&$r) => $r['provenance']['identity.cask']['note'] = 'confirmé par le producteur'));
        $this->apply($update);
        $this->assertNotNull($b->refresh()->cask);
        $this->assertSame('confirmé par le producteur', $snapshot()['note']);
        $this->assertNotSame([], FieldProvenance::query()->where('field', 'identity.cask')->first()->sources()->pluck('sources.id')->all());

        app(ImportReverter::class)->revert($update);
        $this->assertNull($b->refresh()->cask, 'valeur restaurée');
        $this->assertSame($before, $snapshot(), 'provenance restaurée');
    }

    public function test_revert_has_no_time_threshold(): void
    {
        // Modifiée tout de suite après l'import : conservée.
        $b = $this->importCatalogue();
        $b->update(['region' => 'Corrigé par Lionel']);
        $plan = app(ImportReverter::class)->preview(ImportBatch::query()->firstOrFail());
        $this->assertSame([$b->name => 'fiche modifiée après l’import'], $plan['keep_bottles']);

        // Simplement relue des semaines plus tard, sans modification : supprimable.
        $b->update(['region' => 'Jura (fictif)']);
        $b->touch();
        $this->travel(30)->days();
        $plan = app(ImportReverter::class)->preview(ImportBatch::query()->firstOrFail());
        $this->assertSame([$b->name], $plan['remove_bottles']);
    }

    public function test_revert_keeps_imported_private_rows_edited_later_and_any_later_link(): void
    {
        $b = $this->importCatalogue();
        $notes = $this->analyze($this->copy(self::NOTES));
        $this->apply($notes);
        $rating = $b->ownerRatings()->first();
        $rating->update(['comment' => 'Corrigé par Lionel']);

        $plan = app(ImportReverter::class)->preview($notes);
        $this->assertCount(1, $plan['keep_rows']);
        app(ImportReverter::class)->revert($notes);
        $this->assertSame('Corrigé par Lionel', $rating->fresh()->comment, 'évaluation modifiée conservée');
        $this->assertSame(0, $b->acquisitions()->count(), 'achat non modifié retiré');

        // Une photo ajoutée plus tard suffit à garder la fiche lors de l'annulation du catalogue.
        $b->media()->create(['uuid' => (string) Str::uuid7(), 'kind' => 'original', 'variant' => 'master', 'path' => 'media/x.webp', 'mime' => 'image/webp', 'sha256' => str_repeat('a', 64), 'guest_visible' => false]);
        $catalogue = ImportBatch::query()->where('package_kind', 'catalogue')->firstOrFail();
        $this->assertArrayHasKey($b->name, app(ImportReverter::class)->preview($catalogue)['keep_bottles']);
    }

    public function test_reverting_the_catalogue_never_loses_a_later_notes_import(): void
    {
        $b = $this->importCatalogue();
        $this->apply($this->analyze($this->copy(self::NOTES)));
        $catalogue = ImportBatch::query()->where('package_kind', 'catalogue')->firstOrFail();

        app(ImportReverter::class)->revert($catalogue);
        $b->refresh();
        $this->assertTrue($b->from_reverted_import);
        $this->assertSame(1, $b->ownerRatings()->count());
        $this->assertSame(1, $b->acquisitions()->count());
        $this->assertSame('82.00', $b->ownerNote->market_price_chf);
        $this->assertGreaterThan(0, $b->sources()->count(), 'contenu de la fiche gardé avec elle');
    }

    public function test_vermouth_category_is_read_from_etif_1_2_only(): void
    {
        $vermouth = function (string $version) {
            return function (&$r) use ($version) {
                $r['format_version'] = $version;
                $r['identity']['category'] = 'vermouths-et-aperitifs';
                unset($r['identity']['type_details']);
            };
        };
        $old = $this->analyze($this->copy(self::CATALOGUE, $vermouth('1.1.0')))->items()->where('record_id', self::VAL)->first();
        $this->assertSame('blocked', $old->status);
        $this->assertStringContainsString('réservée à ETIF 1.2', implode(' ', $old->errors()));

        $this->apply($this->analyze($this->copy(self::CATALOGUE, $vermouth('1.2.0'))));
        $b = Bottle::query()->where('import_record_id', self::VAL)->firstOrFail();
        $this->assertSame('vermouths-et-aperitifs', Category::query()->find($b->category_id)->slug);
    }

    public function test_quality_warnings_are_kept_and_drafts_can_be_corrected(): void
    {
        $batch = $this->analyze($this->copy(self::CATALOGUE, fn (&$r) => $r['quality'] = ['warnings' => ['Lot illisible : vérifier la bouteille.'], 'notes_for_lionel' => 'Prix estimé.']));
        $this->apply($batch);
        $b = Bottle::query()->where('import_record_id', self::VAL)->firstOrFail();
        $this->assertContains('Lot illisible : vérifier la bouteille.', $b->import_quality['warnings']);
        $admin = $this->makeAdmin();
        $this->actingAs($admin)->getJson("/gestion/api/collection/bottles/{$b->uuid}")->assertOk()
            ->assertJsonPath('bottle.importQuality.notes_for_lionel', 'Prix estimé.');

        // Brouillon corrigé dans la gestion : contrôlé puis validable.
        $draft = $batch->items()->where('status', 'draft')->firstOrFail();
        $payload = $draft->payload;
        $payload['preparation_status'] = 'ready';
        $revised = app(ImportAnalyzer::class)->revise($draft, $payload);
        $this->assertSame('pending', $revised->status);
        $this->assertSame([$draft->record_id], $this->apply($batch)['applied']);

        // Correction invalide : refusée avec les erreurs, sans perdre la fiche.
        $other = $this->analyze($this->copy(self::CATALOGUE))->items()->where('status', 'draft')->firstOrFail();
        $bad = $other->payload;
        $bad['identity']['abv'] = 'fort';
        $this->assertSame('blocked', app(ImportAnalyzer::class)->revise($other, $bad)->status);
        $this->assertSame($other->payload, ImportItem::query()->find($other->id)->payload);
    }

    public function test_values_distinguish_zero_null_and_empty_string(): void
    {
        $this->assertFalse(ImportAnalyzer::same(0, null));
        $this->assertFalse(ImportAnalyzer::same('', null));
        $this->assertFalse(ImportAnalyzer::same(0, ''));
        $this->assertFalse(ImportAnalyzer::same('0', null));
        $this->assertFalse(ImportAnalyzer::same(false, 0));
        $this->assertTrue(ImportAnalyzer::same(12, '12.0'));
        $this->assertTrue(ImportAnalyzer::same(null, null));
        $this->assertFalse(ImportAnalyzer::same(['a' => null], ['a' => '']));
        $this->assertTrue(ImportAnalyzer::same(['a' => 1], ['a' => '1']));
    }

    public function test_an_explicit_target_can_be_chosen_among_probable_matches(): void
    {
        $b = $this->importCatalogue();
        $b->forceFill(['import_package_id' => null, 'import_record_id' => null, 'cask' => null])->save();
        Media::query()->update(['source_sha256' => null]);
        $batch = $this->analyze($this->copy(self::CATALOGUE));
        $item = $batch->items()->where('record_id', self::VAL)->first();
        $this->assertNull($item->bottle_id);

        try {
            app(ImportAnalyzer::class)->target($item, (string) Str::uuid());
            $this->fail('cible hors des correspondances acceptée');
        } catch (RuntimeException) {
        }
        $item = app(ImportAnalyzer::class)->target($item, $b->uuid);
        $this->assertSame('update', $item->decision);
        $this->assertSame($b->id, $item->bottle_id);
        $this->assertContains('cask', array_column($item->diff, 'field'));

        $out = $this->apply($batch, ['tokens' => [self::VAL => ImportAnalyzer::token($item)]], [self::VAL]);
        $this->assertSame([self::VAL], $out['applied'], json_encode($out, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, Bottle::query()->count());
        $this->assertNotNull($b->refresh()->cask);
    }

    public function test_replacement_needs_a_new_review_when_the_target_value_changed(): void
    {
        $b = $this->importCatalogue();
        $b->forceFill(['cask' => 'Fût choisi par Lionel'])->save();
        $batch = $this->analyze($this->copy(self::CATALOGUE));
        $item = $batch->items()->where('record_id', self::VAL)->first();
        $token = ImportAnalyzer::token($item);
        $b->forceFill(['cask' => 'Modifié entre la revue et l’application'])->save();

        $options = ['tokens' => [self::VAL => $token], 'accept_fields' => [self::VAL => ['cask']]];
        $out = $this->apply($batch, $options, [self::VAL]);
        $this->assertStringContainsString('ont changé depuis la revue', $out['refused'][self::VAL]);
        $this->assertSame('Modifié entre la revue et l’application', $b->refresh()->cask);

        $item->refresh();
        $this->assertSame('Modifié entre la revue et l’application', collect($item->diff)->firstWhere('field', 'cask')['current']);
        $out = $this->apply($batch, ['tokens' => [self::VAL => ImportAnalyzer::token($item)]] + $options, [self::VAL]);
        $this->assertSame([self::VAL], $out['applied']);
        $this->assertNotSame('Modifié entre la revue et l’application', $b->refresh()->cask);
    }

    public function test_a_correction_invalidates_the_previous_review(): void
    {
        $batch = $this->analyze($this->copy(self::CATALOGUE));
        $item = $batch->items()->where('record_id', self::VAL)->first();
        $token = ImportAnalyzer::token($item);
        $payload = $item->payload;
        $payload['story']['text'] = 'Histoire corrigée après la revue.';
        app(ImportAnalyzer::class)->revise($item, $payload);

        $out = $this->apply($batch, ['tokens' => [self::VAL => $token], 'validate_story' => [self::VAL]], [self::VAL]);
        $this->assertArrayHasKey(self::VAL, $out['refused']);
        $this->assertSame(0, Bottle::query()->count());
    }

    public function test_pending_notes_are_reanalysed_after_the_catalogue_import(): void
    {
        $notes = $this->analyze($this->copy(self::NOTES));
        $this->assertSame('blocked', $notes->items()->first()->status);
        $this->importCatalogue();
        $counts = app(ImportAnalyzer::class)->refresh($notes);
        $this->assertSame(['pending' => 1], $counts);
        $this->assertSame('attach', $notes->items()->first()->decision);
    }

    public function test_reverting_keeps_a_source_reused_by_a_later_import(): void
    {
        $b = $this->importCatalogue();
        Source::query()->where('bottle_id', $b->id)->delete();
        $second = $this->analyze($this->copy(self::CATALOGUE));
        $this->apply($second);
        $sources = Source::query()->where('bottle_id', $b->id)->pluck('id')->all();
        $this->assertNotEmpty($sources);

        $this->apply($this->analyze($this->copy(self::CATALOGUE)), ['accept_external_ratings' => [self::VAL]]);
        $used = ExternalRating::query()->where('bottle_id', $b->id)->whereNotNull('source_id')->pluck('source_id')->all();
        $this->assertNotEmpty($used, 'avis externe rattaché à une source existante');

        $plan = app(ImportReverter::class)->revert($second);
        $this->assertNotEmpty(array_filter($plan['keep_rows'], fn ($r) => str_contains($r, 'réutilisée')));
        foreach ($used as $id) {
            $this->assertNotNull(Source::query()->find($id), 'source réutilisée conservée');
        }
    }
}
