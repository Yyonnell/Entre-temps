<?php

namespace Tests\Feature;

use App\Ai\AiSettings;
use App\Ai\VisualCheck;
use App\Models\AiJob;
use App\Models\Bottle;
use App\Models\FieldProvenance;
use App\Models\Media;
use App\Models\User;
use App\Support\BottlePhoto;
use App\Support\RecentAuth;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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
        $this->assertNotEmpty(collect($detail->json('photos'))->where('needsReview', true)->all());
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
        $this->assertSame('estimated', FieldProvenance::query()->where('bottle_id', $bottle->id)->where('field', 'identity.name')->value('certainty'));
        $abv = FieldProvenance::query()->where('bottle_id', $bottle->id)->where('field', 'identity.abv')->firstOrFail();
        $this->assertSame(['sourced', 'high'], [$abv->certainty, $abv->confidence]);
        $this->assertSame('https://exemple.invalid/simulation', $abv->sources()->value('url'));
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

    public function test_visual_is_published_only_after_explicit_approval_and_can_be_refused(): void
    {
        ['bottle' => $bottle, 'job' => $job] = $this->photoDraft();
        $pending = Media::query()->where('bottle_id', $bottle->id)->where('needs_owner_review', true)->firstOrFail();
        $this->admin()->postJson("/gestion/api/collection/bottles/{$bottle->uuid}/visuals/{$pending->uuid}/approve")->assertOk();
        $this->assertSame(3, Media::query()->where('bottle_id', $bottle->id)->where('source_sha256', $pending->source_sha256)->where('guest_visible', true)->count());

        // Nouvelle demande, nouveau visuel en attente, puis refus : ses fichiers disparaissent.
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $bottle->uuid, 'kind' => 'identification'])->assertCreated();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 1);
        $second = AiJob::query()->latest('id')->firstOrFail();
        $paths = Media::query()->where('bottle_id', $bottle->id)->where('needs_owner_review', true)->pluck('path')->all();
        $this->assertCount(3, $paths);
        $this->admin()->postJson("/gestion/api/ia/demandes/{$second->uuid}/visuel/refus")->assertOk();
        $this->assertSame(0, Media::query()->where('bottle_id', $bottle->id)->where('needs_owner_review', true)->count());
        foreach ($paths as $p) {
            Storage::disk('local')->assertMissing($p);
        }
        $this->admin()->postJson("/gestion/api/ia/demandes/{$second->uuid}/visuel/refus")->assertUnprocessable();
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

    public function test_task_can_submit_a_checked_visual_for_an_open_job_only(): void
    {
        Config::set('entretemps.ai.task_unlocked', true);
        Config::set('entretemps.ai.task_fire_url', 'https://api.anthropic.com/v1/claude_code/routines/trig_01TEST/fire');
        Config::set('entretemps.ai.task_fire_token', 'jeton-fictif-de-test');
        Http::fake(['api.anthropic.com/*' => Http::response([], 200)]);
        AiSettings::put(['provider' => 'tache_claude']);
        $bottle = Bottle::query()->orderBy('id')->firstOrFail();
        $id = $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $bottle->uuid, 'kind' => 'identification'])->json('id');
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 1);
        $token = $this->admin()->postJson('/gestion/api/ia/jetons', ['name' => 'Tâche'])->json('token');
        $send = fn (\GdImage $img) => $this->withToken($token)->post("/api/ia/demandes/{$id}/visuel", ['visuel' => $this->upload($img)], ['Accept' => 'application/json']);

        $send($this->image())->assertUnprocessable()->assertJsonPath('errors.visual.0', fn ($m) => str_contains($m, 'transparent'));
        $send($this->image(transparent: true))->assertOk();
        $this->assertSame(3, Media::query()->where('bottle_id', $bottle->id)->where('needs_owner_review', true)->where('guest_visible', false)->count());

        $this->admin()->postJson("/gestion/api/ia/demandes/{$id}/annulation")->assertOk();
        $send($this->image(transparent: true))->assertNotFound();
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
