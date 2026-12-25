<?php

namespace Tests\Feature;

use App\Ai\AiSettings;
use App\Ai\MaskComposite;
use App\Ai\ProposalApplier;
use App\Ai\VisualCheck;
use App\Ai\VisualProposal;
use App\Models\AiJob;
use App\Models\Bottle;
use App\Models\FieldProvenance;
use App\Models\Media;
use App\Models\Source;
use App\Models\User;
use App\Support\BottlePhoto;
use App\Support\RecentAuth;
use Database\Seeders\DemoSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Tests\TestCase;

/**
 * Lot 2b (décision 0017) : ajout par photo en simulation. Brouillon privé, propositions
 * revues et appliquées champ par champ, visuel transparent contrôlé puis validé par Lionel.
 */
class AiPhotoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/et-ia-'.bin2hex(random_bytes(4));
        mkdir($this->tmp.'/storage/app/private', 0700, true);
        $this->app->useStoragePath($this->tmp.'/storage');
        Config::set('filesystems.disks.local.root', $this->tmp.'/storage/app/private');
        Storage::forgetDisk('local');
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
        AiSettings::put(['enabled' => true]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    private function admin(): static
    {
        return $this->actingAs($this->admin)->withSession([RecentAuth::CONFIRMED => time()]);
    }

    /** Photo fictive : bouteille sombre sur fond clair uni (ou fond transparent). */
    private function image(int $w = 400, int $h = 600, bool $transparent = false, ?array $box = null): \GdImage
    {
        $img = imagecreatetruecolor($w, $h);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, $transparent ? imagecolorallocatealpha($img, 0, 0, 0, 127) : imagecolorallocate($img, 240, 240, 236));
        [$x1, $y1, $x2, $y2] = $box ?? [(int) ($w * 0.38), (int) ($h * 0.1), (int) ($w * 0.62), (int) ($h * 0.92)];
        imagefilledrectangle($img, $x1, $y1, $x2, $y2, imagecolorallocate($img, 70, 40, 20));

        return $img;
    }

    private function upload(\GdImage $img, string $name = 'bouteille.png'): UploadedFile
    {
        $path = $this->tmp.'/'.bin2hex(random_bytes(4)).'.png';
        imagepng($img, $path);

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    /** @return array{bottle: Bottle, job: AiJob} */
    private function photoDraft(): array
    {
        $r = $this->admin()->post('/gestion/api/ia/photos', ['photos' => [$this->upload($this->image())], 'category' => 'whisky'], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertOk()->assertJsonPath('sent', 1);

        return [
            'bottle' => Bottle::query()->where('uuid', $r->json('created.0.bottle'))->firstOrFail(),
            'job' => AiJob::query()->where('uuid', $r->json('created.0.job'))->firstOrFail(),
        ];
    }

    public function test_photos_create_private_drafts_with_a_pending_transparent_visual(): void
    {
        ['bottle' => $bottle, 'job' => $job] = $this->photoDraft();
        $this->assertSame(['photo_ia', null], [$bottle->draft_source, $bottle->published_at]);
        $this->assertStringStartsWith('À identifier', $bottle->name);
        $this->assertSame(AiJob::DONE, $job->fresh()->status);
        $this->assertSame(5, $job->proposals()->count());

        $pending = Media::query()->where('bottle_id', $bottle->id)->where('needs_owner_review', true)->get();
        $this->assertSame(['detail', 'master', 'thumb'], $pending->pluck('variant')->sort()->values()->all());
        $this->assertTrue($pending->every(fn (Media $m) => $m->has_alpha && ! $m->guest_visible && ! $m->is_primary && $m->kind === 'harmonized'));
        // Le visuel proposé est vraiment transparent dans le fichier stocké.
        $master = $pending->firstWhere('variant', 'master');
        $this->assertTrue(BottlePhoto::hasTransparency(imagecreatefromwebp(Storage::disk('local')->path($master->path))));

        $detail = $this->admin()->getJson("/gestion/api/ia/demandes/{$job->uuid}")->assertOk();
        $detail->assertJsonPath('bottle.draft', true)->assertJsonPath('bottle.published', false)->assertJsonCount(5, 'proposals');
        $detail->assertJsonPath('visual.transparent', true)->assertJsonPath('visual.simulated', true)->assertJsonPath('visual.source', $master->source_sha256);
    }

    public function test_photo_capture_requires_ai_enabled_and_valid_images(): void
    {
        AiSettings::put(['enabled' => false]);
        $this->admin()->post('/gestion/api/ia/photos', ['photos' => [$this->upload($this->image())], 'category' => 'whisky'], ['Accept' => 'application/json'])->assertUnprocessable();
        AiSettings::put(['enabled' => true]);
        $text = UploadedFile::fake()->createWithContent('faux.png', 'pas une image');
        $this->admin()->post('/gestion/api/ia/photos', ['photos' => [$text], 'category' => 'whisky'], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('errors.0', fn ($m) => str_contains($m, 'Photo 1'));
        $this->assertSame(0, Bottle::query()->whereNotNull('draft_source')->count());
        $this->admin()->post('/gestion/api/ia/photos', ['photos' => array_fill(0, 11, $this->upload($this->image())), 'category' => 'whisky'], ['Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_accepted_fields_are_written_with_source_and_certainty_without_publishing(): void
    {
        ['bottle' => $bottle, 'job' => $job] = $this->photoDraft();
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/decisions", ['accept' => ['name', 'abv'], 'refuse' => ['country', 'character', 'description']])
            ->assertOk()->assertJsonPath('applied', ['name', 'abv']);
        $bottle->refresh();
        $this->assertStringStartsWith('Bouteille simulée', $bottle->name);
        $this->assertEquals(43, $bottle->abv);
        $this->assertNull($bottle->country);
        $this->assertNull($bottle->published_at);
        // Donnée simulée : jamais « sourcée », source fictive explicite et sans URL, fiche marquée.
        $this->assertSame(Bottle::DRAFT_SIMULATION, $bottle->draft_source);
        $this->assertSame('estimated', FieldProvenance::query()->where('bottle_id', $bottle->id)->where('field', 'identity.name')->value('certainty'));
        $abv = FieldProvenance::query()->where('bottle_id', $bottle->id)->where('field', 'identity.abv')->firstOrFail();
        $this->assertSame(['estimated', 'low', ProposalApplier::SIMULATION_NOTE], [$abv->certainty, $abv->confidence, $abv->note]);
        $this->assertSame([ProposalApplier::SIMULATION_SOURCE, null], [$abv->sources()->value('title'), $abv->sources()->value('url')]);
        $this->assertSame(['acceptee', 'acceptee', 'refusee', 'refusee', 'refusee'], $job->proposals()->orderByRaw("FIELD(field, 'name', 'abv', 'country', 'character', 'description')")->pluck('status')->all());
        // Plus rien en attente : une nouvelle décision est refusée.
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/decisions", ['accept' => ['country'], 'refuse' => []])->assertUnprocessable();
    }

    public function test_decisions_are_refused_before_completion_and_on_verified_fields(): void
    {
        ['bottle' => $bottle, 'job' => $job] = $this->photoDraft();
        FieldProvenance::query()->create(['bottle_id' => $bottle->id, 'field' => 'identity.abv', 'certainty' => 'verified_by_owner']);
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/decisions", ['accept' => ['abv'], 'refuse' => []])
            ->assertUnprocessable()->assertJsonPath('errors.accept.0', fn ($m) => str_contains($m, 'vérifié'));
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/decisions", ['accept' => ['abv'], 'refuse' => ['abv']])->assertUnprocessable();
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/decisions", ['accept' => ['published_at'], 'refuse' => []])->assertUnprocessable();
        $job->forceFill(['status' => AiJob::RUNNING])->save();
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/decisions", ['accept' => ['name'], 'refuse' => []])->assertUnprocessable();
        $this->assertStringStartsWith('À identifier', $bottle->fresh()->name);
    }

    public function test_visual_is_promoted_as_primary_only_after_explicit_approval_of_its_own_group(): void
    {
        ['bottle' => $bottle, 'job' => $job] = $this->photoDraft();
        $first = VisualProposal::group($job)->firstOrFail();
        // La validation générique de la collection ne touche pas un visuel de la saisie assistée.
        $this->admin()->postJson("/gestion/api/collection/bottles/{$bottle->uuid}/visuals/{$first->uuid}/approve")->assertNotFound();
        // Empreinte inconnue (revue obsolète) : refusé.
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/visuel/validation", ['source' => str_repeat('0', 64)])->assertUnprocessable();
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/visuel/validation", ['source' => $first->source_sha256])->assertOk();

        $bottle->refresh();
        $primary = Media::query()->where('bottle_id', $bottle->id)->where('is_primary', true)->get();
        $this->assertSame(['detail', 'master', 'thumb'], $primary->pluck('variant')->sort()->values()->all());
        $this->assertTrue($primary->every(fn (Media $m) => $m->source_sha256 === $first->source_sha256 && $m->guest_visible && ! $m->needs_owner_review && $m->has_alpha));
        $this->assertSame(0, Media::query()->where('bottle_id', $bottle->id)->where('kind', 'harmonized')->where('is_primary', true)->where('source_sha256', '!=', $first->source_sha256)->count());
        $this->assertNull($bottle->published_at);
        $this->assertSame(Bottle::DRAFT_SIMULATION, $bottle->draft_source);
        $this->admin()->getJson("/gestion/api/ia/demandes/{$job->uuid}")->assertJsonPath('visual', null)->assertJsonPath('current.transparent', true);
        // Une seconde validation du même groupe est obsolète.
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/visuel/validation", ['source' => $first->source_sha256])->assertUnprocessable();
    }

    public function test_two_jobs_keep_their_own_visuals_and_refusal_touches_only_its_group(): void
    {
        ['bottle' => $bottle, 'job' => $job1] = $this->photoDraft();
        // Visuel en attente issu d'un import (sans demande) : jamais touché par la revue IA.
        $imported = Media::query()->create([
            'uuid' => (string) Str::uuid7(), 'bottle_id' => $bottle->id, 'kind' => 'harmonized', 'variant' => 'detail',
            'path' => "media/{$bottle->uuid}/import.webp", 'mime' => 'image/webp', 'width' => 10, 'height' => 10, 'has_alpha' => true,
            'sha256' => str_repeat('a', 64), 'source_sha256' => str_repeat('b', 64), 'guest_visible' => false, 'is_primary' => false,
            'needs_owner_review' => true, 'origin' => 'external', 'processing_method' => 'none',
        ]);
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $bottle->uuid, 'kind' => 'identification'])->assertCreated();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 1);
        $job2 = AiJob::query()->latest('id')->firstOrFail();

        $g1 = VisualProposal::group($job1)->get();
        $g2 = VisualProposal::group($job2)->get();
        $this->assertCount(3, $g1);
        $this->assertCount(3, $g2);
        $this->admin()->getJson("/gestion/api/ia/demandes/{$job1->uuid}")->assertJsonPath('visual.source', $g1->first()->source_sha256);

        // Décision portant l'empreinte de l'autre demande : obsolète, rien ne bouge.
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job1->uuid}/visuel/refus", ['source' => str_repeat('c', 64)])->assertUnprocessable();
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job1->uuid}/visuel/refus", ['source' => $g1->first()->source_sha256])->assertOk();
        $this->assertSame(0, VisualProposal::group($job1)->count());
        $this->assertSame(3, VisualProposal::group($job2)->count());
        $this->assertNotNull($imported->fresh());
        foreach ($g1 as $m) {
            Storage::disk('local')->assertMissing($m->path);
        }
        foreach ($g2 as $m) {
            Storage::disk('local')->assertExists($m->path);
        }
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job1->uuid}/visuel/refus", ['source' => $g1->first()->source_sha256])->assertUnprocessable();
    }

    public function test_simulation_never_touches_a_published_or_real_sheet(): void
    {
        $real = Bottle::query()->whereNotNull('published_at')->whereNull('draft_source')->orderBy('id')->firstOrFail();
        $real->forceFill(['is_demo' => false])->save();
        $snapshot = fn () => array_intersect_key($real->fresh()->getRawOriginal(), array_flip(['name', 'abv', 'country', 'published_at', 'draft_source', 'updated_at']));
        $before = $snapshot();
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $real->uuid, 'kind' => 'identification'])->assertCreated();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 1);
        $job = AiJob::query()->latest('id')->firstOrFail();

        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/decisions", ['accept' => ['name', 'abv'], 'refuse' => []])
            ->assertUnprocessable()->assertJsonPath('errors.accept.0', fn ($m) => str_contains($m, 'brouillon'));
        $visual = VisualProposal::group($job)->first();
        if ($visual) {
            $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/visuel/validation", ['source' => $visual->source_sha256])->assertUnprocessable();
            $this->assertSame(3, VisualProposal::group($job)->count());
        }
        $this->assertSame($before, $snapshot());
        $this->assertSame(0, FieldProvenance::query()->where('bottle_id', $real->id)->where('note', ProposalApplier::SIMULATION_NOTE)->count());
        // Le refus reste possible : il ne modifie aucune valeur.
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/decisions", ['accept' => [], 'refuse' => ['name', 'abv', 'country', 'character', 'description']])->assertOk();
    }

    public function test_simulated_draft_cannot_be_published_until_explicit_exit(): void
    {
        ['bottle' => $bottle, 'job' => $job] = $this->photoDraft();
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/decisions", ['accept' => ['name', 'abv'], 'refuse' => ['country', 'character', 'description']])->assertOk();
        $visual = VisualProposal::group($job)->firstOrFail();
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/visuel/validation", ['source' => $visual->source_sha256])->assertOk();
        $bottle->refresh();

        // Publication refusée par tous les chemins : API de la collection, puis modèle.
        $this->admin()->putJson("/gestion/api/collection/bottles/{$bottle->uuid}", ['category' => 'whisky', 'name' => 'Nom réel', 'published' => true])
            ->assertUnprocessable()->assertJsonPath('errors.published.0', fn ($m) => str_contains($m, 'simulées'));
        $this->assertNull($bottle->fresh()->published_at);
        try {
            $bottle->forceFill(['published_at' => now()])->save();
            $this->fail('Publication d’un brouillon simulé acceptée.');
        } catch (ValidationException) {
        }
        // Même forcé en base, il reste hors carte.
        Bottle::query()->whereKey($bottle->id)->update(['published_at' => now(), 'status' => Bottle::STATUS_AVAILABLE]);
        $this->assertFalse(Bottle::query()->onCard()->whereKey($bottle->id)->exists());
        Bottle::query()->whereKey($bottle->id)->update(['published_at' => null]);

        // Sortie refusée tant que des valeurs simulées restent.
        $this->admin()->postJson("/gestion/api/ia/brouillons/{$bottle->uuid}/sortie-simulation")
            ->assertUnprocessable()->assertJsonPath('errors.bottle.0', fn ($m) => str_contains($m, 'name') && str_contains($m, 'abv'));
        $bottle->refresh()->forceFill(['name' => 'Nom vérifié', 'abv' => 46])->save();
        $this->admin()->postJson("/gestion/api/ia/brouillons/{$bottle->uuid}/sortie-simulation")->assertOk();

        $bottle->refresh();
        $this->assertSame(Bottle::DRAFT_PHOTO, $bottle->draft_source);
        $this->assertSame(0, FieldProvenance::query()->where('bottle_id', $bottle->id)->where('note', ProposalApplier::SIMULATION_NOTE)->count());
        $this->assertSame(0, Media::query()->where('bottle_id', $bottle->id)->where('processing->engine', 'simule')->count());
        Storage::disk('local')->assertMissing($visual->path);
        $this->assertSame(0, Source::query()->where('bottle_id', $bottle->id)->where('title', ProposalApplier::SIMULATION_SOURCE)->count());
        // La photo réelle redevient principale, puis la publication suit le parcours habituel.
        $this->assertTrue(Media::query()->where('bottle_id', $bottle->id)->where('is_primary', true)->where('guest_visible', true)->exists());
        $bottle->forceFill(['published_at' => now()])->save();
        $this->assertNotNull($bottle->fresh()->published_at);
        $this->admin()->postJson("/gestion/api/ia/brouillons/{$bottle->uuid}/sortie-simulation")->assertUnprocessable();
    }

    public function test_failed_image_write_leaves_no_phantom_media_and_keeps_the_previous_group(): void
    {
        ['bottle' => $bottle, 'job' => $job] = $this->photoDraft();
        $before = Media::query()->where('bottle_id', $bottle->id)->orderBy('id')->get(['id', 'path']);
        $files = collect(Storage::disk('local')->allFiles())->sort()->values()->all();

        // Disque dont l'écriture échoue sans exception (comportement par défaut, throw = false).
        $root = config('filesystems.disks.local.root');
        $adapter = new LocalFilesystemAdapter($root);
        $failing = new class(new Filesystem($adapter), $adapter, ['root' => $root]) extends FilesystemAdapter
        {
            public function put($path, $contents, $options = [])
            {
                return false;
            }
        };
        Storage::set('local', $failing);

        $job->forceFill(['status' => AiJob::RUNNING])->save();
        try {
            VisualProposal::store($job, $this->image(transparent: true), 'simule');
            $this->fail('Écriture en échec non détectée.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Écriture', $e->getMessage());
        }
        // Nouvelle photo de la collection : même garantie.
        $this->admin()->post("/gestion/api/collection/bottles/{$bottle->uuid}/photo", ['photo' => $this->upload($this->image())], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'Écriture'));

        Storage::forgetDisk('local');
        $this->assertEquals($before->toArray(), Media::query()->where('bottle_id', $bottle->id)->orderBy('id')->get(['id', 'path'])->toArray());
        $this->assertSame($files, collect(Storage::disk('local')->allFiles())->sort()->values()->all());
        foreach ($before as $m) {
            Storage::disk('local')->assertExists($m->path);
        }
    }

    public function test_old_files_are_deleted_only_after_the_outer_commit(): void
    {
        ['bottle' => $bottle, 'job' => $job] = $this->photoDraft();
        $old = VisualProposal::group($job)->pluck('path')->all();
        $job->forceFill(['status' => AiJob::RUNNING])->save();
        try {
            DB::transaction(function () use ($job) {
                VisualProposal::store($job, $this->image(transparent: true, box: [140, 40, 260, 560]), 'simule');
                throw new \RuntimeException('échec après coup');
            });
        } catch (\RuntimeException) {
        }
        // Transaction englobante annulée : l'ancien groupe est intact, lignes ET fichiers.
        $this->assertSame($old, VisualProposal::group($job)->pluck('path')->all());
        foreach ($old as $p) {
            Storage::disk('local')->assertExists($p);
        }
    }

    public function test_visual_check_refuses_doubtful_cutouts(): void
    {
        $this->assertSame([], VisualCheck::issues($this->image(transparent: true)));
        $this->assertNotEmpty(VisualCheck::issues($this->image()));                                     // fond opaque
        $this->assertNotEmpty(VisualCheck::issues($this->image(transparent: true, box: [0, 60, 120, 540])));  // coupée à gauche
        $this->assertNotEmpty(VisualCheck::issues($this->image(transparent: true, box: [60, 250, 340, 380]))); // plus large que haute
        $this->assertNotEmpty(VisualCheck::issues($this->image(transparent: true, box: [195, 295, 200, 300]))); // presque vide
        $this->assertNotEmpty(VisualCheck::issues($this->image(100, 150, true)));                       // trop petite
    }

    public function test_task_submits_only_a_mask_and_the_server_composes_a_faithful_visual(): void
    {
        Config::set('entretemps.ai.task_unlocked', true);
        Config::set('entretemps.ai.task_fire_url', 'https://api.anthropic.com/v1/claude_code/routines/trig_01TEST/fire');
        Config::set('entretemps.ai.task_fire_token', 'jeton-fictif-de-test');
        Http::fake(['api.anthropic.com/*' => Http::response([], 200)]);
        AiSettings::put(['provider' => 'tache_claude']);
        // Brouillon photo : la photo originale est une bouteille sombre sur fond clair (400 × 600).
        $r = $this->admin()->post('/gestion/api/ia/photos', ['photos' => [$this->upload($this->image())], 'category' => 'whisky'], ['Accept' => 'application/json'])->assertCreated();
        $id = $r->json('created.0.job');
        $bottle = Bottle::query()->where('uuid', $r->json('created.0.bottle'))->firstOrFail();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 1);
        $token = $this->admin()->postJson('/gestion/api/ia/jetons', ['name' => 'Tâche'])->json('token');

        $photo = $this->withToken($token)->get("/api/ia/demandes/{$id}/photo")->assertOk();
        $sha = $photo->headers->get('X-Photo-Sha256');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $sha);
        $send = fn (\GdImage $mask, ?string $photoSha = null) => $this->withToken($token)->post("/api/ia/demandes/{$id}/masque",
            ['masque' => $this->upload($mask), 'photo_sha256' => $photoSha ?? $sha], ['Accept' => 'application/json']);

        // Masque en luminance : blanc sur la bouteille, noir ailleurs.
        $mask = fn (int $w = 400, int $h = 600) => tap(imagecreatetruecolor($w, $h), fn ($m) => imagefilledrectangle($m, (int) ($w * 0.38), (int) ($h * 0.1), (int) ($w * 0.62), (int) ($h * 0.92), imagecolorallocate($m, 255, 255, 255)));

        $send($mask(300, 450))->assertUnprocessable()->assertJsonValidationErrors('masque');              // dimensions différentes
        $send($mask(), str_repeat('a', 64))->assertUnprocessable()->assertJsonValidationErrors('photo_sha256'); // autre photo
        $full = imagecreatetruecolor(400, 600);
        imagefill($full, 0, 0, imagecolorallocate($full, 255, 255, 255));
        $send($full)->assertUnprocessable()->assertJsonPath('errors.visual.0', fn ($m) => str_contains($m, 'transparent')); // rien détouré
        $this->withToken($token)->post("/api/ia/demandes/{$id}/visuel", ['visuel' => $this->upload($this->image(transparent: true))], ['Accept' => 'application/json'])->assertNotFound();

        $send($mask())->assertOk();
        $visuals = Media::query()->where('bottle_id', $bottle->id)->where('needs_owner_review', true)->get();
        $this->assertSame(3, $visuals->where('guest_visible', false)->count());

        // Fidélité : la partie opaque du visuel a la couleur de la photo (bouteille 70/40/20, à la compression
        // WebP près ; l'égalité exacte des pixels est vérifiée sur la composition elle-même).
        $master = BottlePhoto::decode(Storage::disk('local')->path($visuals->firstWhere('variant', 'master')->path));
        $sum = [0, 0, 0];
        $opaque = 0;
        for ($y = 0; $y < imagesy($master); $y += 7) {
            for ($x = 0; $x < imagesx($master); $x += 7) {
                $p = imagecolorat($master, $x, $y);
                if ((($p >> 24) & 0x7F) === 0) {
                    $opaque++;
                    $sum = [$sum[0] + (($p >> 16) & 0xFF), $sum[1] + (($p >> 8) & 0xFF), $sum[2] + ($p & 0xFF)];
                }
            }
        }
        $this->assertGreaterThan(100, $opaque);
        $this->assertEqualsWithDelta([70, 40, 20], array_map(fn ($v) => $v / $opaque, $sum), 6);

        $this->admin()->postJson("/gestion/api/ia/demandes/{$id}/annulation")->assertOk();
        $send($mask())->assertNotFound();
    }

    public function test_simulated_cutout_of_a_large_photo_stays_within_a_bounded_memory(): void
    {
        $r = $this->admin()->post('/gestion/api/ia/photos', ['photos' => [$this->upload($this->image(4000, 6000))], 'category' => 'whisky'], ['Accept' => 'application/json'])->assertCreated();
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertOk()->assertJsonPath('sent', 1);
        // Original de 24 Mpx : un seul tampon pleine taille (le décodage), le masque est à 800 px.
        $this->assertLessThan(160 * 1024 * 1024, memory_get_peak_usage() - $before);
        $job = AiJob::query()->where('uuid', $r->json('created.0.job'))->firstOrFail();
        $this->assertSame(3, Media::query()->where('bottle_id', $job->bottle_id)->where('needs_owner_review', true)->count());
    }

    public function test_mask_composite_keeps_photo_pixels_and_reads_alpha_or_luminance(): void
    {
        $photo = $this->image(40, 60);
        $lum = imagecreatetruecolor(40, 60);
        imagefilledrectangle($lum, 10, 10, 29, 49, imagecolorallocate($lum, 255, 255, 255));
        $alpha = imagecreatetruecolor(40, 60);
        imagealphablending($alpha, false);
        imagesavealpha($alpha, true);
        imagefill($alpha, 0, 0, imagecolorallocatealpha($alpha, 0, 0, 0, 127));
        imagefilledrectangle($alpha, 10, 10, 29, 49, imagecolorallocatealpha($alpha, 0, 0, 0, 0)); // RGB noir, alpha opaque
        foreach ([$lum, $alpha] as $mask) {
            $out = MaskComposite::compose($photo, $mask);
            $this->assertSame(127, (imagecolorat($out, 2, 2) >> 24) & 0x7F);
            $this->assertSame(0, (imagecolorat($out, 20, 30) >> 24) & 0x7F);
            $this->assertSame(imagecolorat($photo, 20, 30) & 0xFFFFFF, imagecolorat($out, 20, 30) & 0xFFFFFF);
            $this->assertSame(imagecolorat($photo, 2, 2) & 0xFFFFFF, imagecolorat($out, 2, 2) & 0xFFFFFF);
        }
    }

    public function test_draft_marker_never_reaches_the_card(): void
    {
        ['bottle' => $bottle] = $this->photoDraft();
        $bottle->forceFill(['published_at' => now()])->save();
        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        $json = $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $cookie)->getJson('/api/card/bottles')->assertOk()->getContent();
        $card = collect(json_decode((string) $json, true)['bottles'])->firstWhere('id', $bottle->uuid);
        $this->assertNotNull($card);
        foreach (['draft_source', 'draftSource', 'draft'] as $key) {
            $this->assertArrayNotHasKey($key, $card);
        }
        $this->assertStringNotContainsString('photo_ia', (string) $json);
    }
}
